<?php
/**
 * SinNotario.cl - Motor Criptográfico de Generación de PDF
 * Genera el documento con:
 * 1. Encabezado institucional con folio único (SN-XXXX-XXXX)
 * 2. Código QR dinámico de verificación impreso al pie
 * 3. Hash criptográfico SHA-256 inalterable
 * 4. Metadatos de auditoría y sellado bajo Ley N° 19.799
 * 5. Carga directa a la bóveda Cloudflare R2
 */

require_once __DIR__ . '/../../lib/fpdf/fpdf.php';
require_once __DIR__ . '/../../lib/phpqrcode/qrlib.php';
require_once __DIR__ . '/../../api/adapters/StorageR2Adapter.php';
require_once __DIR__ . '/../../database/Database.php';

class PdfContractGenerator extends FPDF {
    private $verificationCode;
    private $docTitle;
    private $qrTempPath;
    private $isSimulation;
    private $activeHost;

    public function __construct($verificationCode, $docTitle, $isSimulation = false) {
        parent::__construct('P', 'mm', 'Letter');
        $this->verificationCode = $verificationCode;
        $this->docTitle = utf8_decode($docTitle);
        $this->isSimulation = (bool)$isSimulation;
        $this->activeHost = self::resolveActiveHost();
        $this->SetMargins(20, 22, 20);
        $this->SetAutoPageBreak(true, 25);

        // Generar QR temporal en PNG
        $this->generateQRCode();
    }

    private static function resolveActiveHost() {
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($host !== '') {
            return preg_replace('/:\d+$/', '', $host);
        }
        $appUrl = getenv('APP_URL') ?: 'https://sinnotario.cl';
        $parsed = parse_url($appUrl, PHP_URL_HOST);
        return $parsed ?: 'sinnotario.cl';
    }

    private function generateQRCode() {
        $verifyUrl = "https://" . $this->activeHost . "/verificar.php?code=" . urlencode($this->verificationCode);
        $tempDir = sys_get_temp_dir();
        $this->qrTempPath = $tempDir . '/qr_' . $this->verificationCode . '.png';
        QRcode::png($verifyUrl, $this->qrTempPath, QR_ECLEVEL_M, 3, 2);
    }

    // Cabecera institucional
    public function Header() {
        if ($this->isSimulation) {
            $this->SetFont('Arial', 'B', 9);
            $this->SetTextColor(217, 119, 6); // Ámbar/Naranja
            $this->Cell(0, 5, utf8_decode('⚠️ PILOTO DE ENSAYO / DOCUMENTO DE PRUEBA B2B — NO TIENE EFECTO VINCULANTE'), 0, 1, 'C');
            $this->Ln(1);
        }

        $this->SetFont('Arial', 'B', 8);
        $this->SetTextColor(15, 42, 74); // Azul Marino
        $this->Cell(0, 5, utf8_decode('SINNOTARIO.CL | PLATAFORMA DE INSTRUMENTOS PRIVADOS Y FIRMA DIGITAL'), 0, 1, 'L');
        
        $this->SetFont('Arial', '', 7);
        $this->SetTextColor(100, 116, 139);
        $this->Cell(0, 4, utf8_decode('CUSTODIA CRIPTOGRÁFICA LEY N° 19.799 | CÓDIGO ÚNICO: ' . $this->verificationCode), 0, 1, 'L');
        
        $this->SetDrawColor(226, 232, 240);
        $this->Line(20, 31, 196, 31);
        $this->Ln(6);
    }

    // Pie de página con QR y Hash de verificación
    public function Footer() {
        $this->SetY(-22);
        $this->SetDrawColor(226, 232, 240);
        $this->Line(20, 257, 196, 257);

        // Incrustar QR al pie izquierdo
        if (file_exists($this->qrTempPath)) {
            $this->Image($this->qrTempPath, 20, 258, 16, 16);
        }

        // Texto legal y folio al centro/derecha
        $this->SetX(38);
        $this->SetFont('Arial', 'B', 7);
        $this->SetTextColor(15, 42, 74);
        $this->Cell(120, 3.5, utf8_decode('Documento Electrónico Válido - Valídalo en ' . $this->activeHost . '/verificar.php'), 0, 0, 'L');
        
        $this->SetFont('Arial', '', 7);
        $this->SetTextColor(100, 116, 139);
        $this->Cell(38, 3.5, utf8_decode('Página ' . $this->PageNo() . ' de {nb}'), 0, 1, 'R');

        $this->SetX(38);
        $this->Cell(0, 3.5, utf8_decode('FOLIO ÚNICO: ' . $this->verificationCode . ' | FECHA EMISIÓN: ' . date('d/m/Y H:i:s')), 0, 1, 'L');
        
        $this->SetX(38);
        $this->Cell(0, 3.5, utf8_decode('Integridad garantizada mediante algoritmo SHA-256 y sellado cronológico TSA.'), 0, 1, 'L');
    }

    public function __destruct() {
        if ($this->qrTempPath && file_exists($this->qrTempPath)) {
            @unlink($this->qrTempPath);
        }
    }
}

class DocumentPdfService {
    private static array $excludedClauses = [];
    private static int $clauseSeqIndex = 0;
    private static ?array $collectedClauses = null;

    /**
     * SOL-0521: Retorna las cláusulas exactas que se imprimirán en el PDF para el Visor en Vivo (Única Fuente de la Verdad).
     */
    public static function previewClauses(string $slug, array $formData, array $docMeta = []): array {
        self::$excludedClauses = is_array($formData['excluded_clauses'] ?? null) ? $formData['excluded_clauses'] : [];
        self::$clauseSeqIndex = 0;
        self::$collectedClauses = [];
        try {
            $doc = array_merge([
                'template_slug' => $slug,
                'titulo' => $docMeta['titulo'] ?? 'Instrumento Privado',
                'template_nombre' => $docMeta['template_nombre'] ?? ($docMeta['titulo'] ?? 'Instrumento Privado'),
                'created_at' => date('Y-m-d H:i:s'),
            ], $docMeta);
            self::renderClauses(null, $doc, $formData);
            return self::$collectedClauses ?? [];
        } finally {
            self::$collectedClauses = null;
        }
    }

    /**
     * Construye y guarda el PDF oficial en Cloudflare R2
     */
    public static function generateAndVaultDocument(int $documentId): array {
        self::$excludedClauses = [];
        self::$clauseSeqIndex = 0;
        $pdo = Database::getInstance();

        // 1. Obtener documento y firmantes
        $stmt = $pdo->prepare("SELECT d.*, t.nombre as template_nombre, t.slug as template_slug, t.categoria FROM documents d LEFT JOIN templates t ON d.template_id = t.id WHERE d.id = ?");
        $stmt->execute([$documentId]);
        $doc = $stmt->fetch();

        if (!$doc) {
            return ['success' => false, 'error' => 'Documento no encontrado'];
        }

        $stmtSig = $pdo->prepare("SELECT * FROM document_signers WHERE document_id = ? ORDER BY id ASC");
        $stmtSig->execute([$documentId]);
        $signers = $stmtSig->fetchAll();

        $formData = json_decode($doc['datos_formulario'] ?? '{}', true);

        // 2. Instanciar Generador PDF
        $isSimulation = !empty($doc['is_simulation']);
        $pdf = new PdfContractGenerator($doc['codigo_verificacion'], $doc['titulo'], $isSimulation);
        $pdf->AliasNbPages();
        $pdf->AddPage();

        // Título del Documento
        $pdf->Ln(4);
        $pdf->SetFont('Arial', 'B', 13);
        $pdf->SetTextColor(15, 42, 74);
        $pdf->Cell(0, 7, utf8_decode(mb_strtoupper($doc['titulo'], 'UTF-8')), 0, 1, 'C');

        $pdf->SetFont('Arial', 'I', 8.5);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->Cell(0, 5, utf8_decode('Instrumento Privado con Firma Electrónica conforme a la Ley N° 19.799'), 0, 1, 'C');
        $pdf->Ln(5);

        // Texto de Comparecencia
        $pdf->SetFont('Arial', '', 9.5);
        $pdf->SetTextColor(30, 41, 59);

        $ciudad = $formData['parte_a_comuna'] ?? ($formData['arrendador_comuna'] ?? 'Santiago');
        $introText = "En la ciudad de {$ciudad}, República de Chile, a " . date('d') . " de " . self::mesEnEspanol(date('m')) . " de " . date('Y') . ", comparecen ante el presente instrumento privado las siguientes partes:";
        $pdf->MultiCell(0, 5, utf8_decode($introText));
        $pdf->Ln(3);

        // Detalle de los Comparecientes
        foreach ($signers as $idx => $s) {
            $numParte = $idx + 1;
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->Cell(0, 5, utf8_decode("COMPARECIENTE N° {$numParte} ({$s['rol_firmante']}):"), 0, 1, 'L');
            
            $pdf->SetFont('Arial', '', 9);
            $partDet = "Don/Doña " . $s['nombre_completo'] . ", cédula nacional de identidad número " . $s['rut'] . ", correo electrónico " . $s['email'] . ", teléfono " . ($s['telefono'] ?: 'No registrado') . ", en adelante indistintamente como el \"" . ucfirst(strtolower($s['rol_firmante'])) . "\".";
            $pdf->MultiCell(0, 4.5, utf8_decode($partDet));
            $pdf->Ln(2);
        }

        // Cláusulas según tipo
        $pdf->Ln(3);
        self::renderClauses($pdf, $doc, $formData);

        // Cláusula de Validez y Firma
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->Cell(0, 5, utf8_decode('VALIDEZ JURÍDICA Y SUMISIÓN A LA LEY N° 19.799:'), 0, 1, 'L');
        $pdf->SetFont('Arial', '', 9);
        $validezText = "Las partes acuerdan y consienten libremente otorgar el presente instrumento en formato electrónico, conviniendo suscribirlo mediante Firma Electrónica conforme a los Artículos 4 y 5 de la Ley N° 19.799 sobre Documentos Electrónicos, Firma Electrónica y Servicios de Certificación. Las partes reconocen que este instrumento produce plena fe probatoria, obligándose en los mismos términos que si lo hubiesen otorgado por escrito en papel, fijando su domicilio convencional en la comuna señalada en la comparecencia y declarando como auténticos sus correos electrónicos para toda notificación formal.";
        $pdf->MultiCell(0, 4.5, utf8_decode($validezText));
        $pdf->Ln(6);

        // Bloque de Firmas al pie
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(0, 5, utf8_decode('CONSTANCIA DE FIRMAS Y SELLOS DE IDENTIDAD DIGITAL:'), 0, 1, 'L');
        $pdf->Ln(2);

        foreach ($signers as $s) {
            $estadoFirma = ($s['estado_firma'] === 'FIRMADO') ? 'FIRMADO DIGITALMENTE' : 'PENDIENTE DE FIRMA ELECTRÓNICA';
            $metodo = $s['metodo_firma'] ?? 'FEA (ClaveÚnica / PSC Acreditado)';
            $fecha = $s['fecha_firma'] ?? 'Pendiente de suscripción';

            $pdf->SetDrawColor(203, 213, 225);
            $pdf->SetFillColor(248, 250, 252);
            $pdf->Rect($pdf->GetX(), $pdf->GetY(), 176, 15, 'DF');

            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(15, 42, 74);
            $pdf->SetXY($pdf->GetX() + 4, $pdf->GetY() + 2);
            $pdf->Cell(110, 4, utf8_decode($s['nombre_completo'] . ' (RUT: ' . $s['rut'] . ') - ' . $s['rol_firmante']), 0, 0, 'L');

            $pdf->SetFont('Arial', 'B', 8);
            $pdf->SetTextColor(($s['estado_firma'] === 'FIRMADO') ? 16 : 180, ($s['estado_firma'] === 'FIRMADO') ? 149 : 83, ($s['estado_firma'] === 'FIRMADO') ? 100 : 9);
            $pdf->Cell(58, 4, utf8_decode($estadoFirma), 0, 1, 'R');

            $pdf->SetXY($pdf->GetX() + 4, $pdf->GetY() + 1);
            $pdf->SetFont('Arial', '', 7.5);
            $pdf->SetTextColor(100, 116, 139);
            $pdf->Cell(0, 4, utf8_decode("Método: {$metodo} | Fecha de estampa: {$fecha}"), 0, 1, 'L');

            $pdf->Ln(6);
        }

        // 3. Generar contenido binario del PDF
        $pdfOutput = $pdf->Output('S');
        $sha256Hash = hash('sha256', $pdfOutput);

        // 4. Subir a Cloudflare R2
        $r2Key = "documents/{$doc['codigo_verificacion']}.pdf";
        $r2 = new StorageR2Adapter();
        $uploadResult = $r2->uploadDocument($r2Key, $pdfOutput, 'application/pdf');

        // 5. Actualizar en Base de Datos
        $stmtUp = $pdo->prepare("UPDATE documents SET pdf_r2_key = ?, pdf_sha256 = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $stmtUp->execute([$r2Key, $sha256Hash, $documentId]);

        return [
            'success' => true,
            'document_id' => $documentId,
            'codigo_verificacion' => $doc['codigo_verificacion'],
            'r2_key' => $r2Key,
            'sha256' => $sha256Hash,
            'r2_uploaded' => $uploadResult['success'] ?? false,
            'size_bytes' => strlen($pdfOutput),
            'pdf_binary' => $pdfOutput
        ];
    }

    private static function renderClauses($pdf, $doc, $formData) {
        self::$excludedClauses = is_array($formData['excluded_clauses'] ?? null) ? $formData['excluded_clauses'] : [];
        self::$clauseSeqIndex = 0;
        $slug = $doc['template_slug'] ?? '';

        switch ($slug) {
            case 'contrato-arriendo-ley-21461':
                $dir = $formData['f_arr_direccion'] ?? ($formData['parte_a_domicilio'] ?? ($formData['propiedad_direccion'] ?? 'Av. Providencia 1234, Depto 402, Providencia'));
                $rolSii = trim((string)($formData['f_arr_rol_sii'] ?? ''));
                $cbrInsc = trim((string)($formData['f_arr_cbr'] ?? ''));
                $destino = trim((string)($formData['f_arr_destino'] ?? 'exclusivamente habitacional y trabajo remoto por parte del arrendatario'));
                $fechaInicioRaw = trim((string)($formData['f_arr_fecha_inicio'] ?? ''));
                $fechaInicio = $fechaInicioRaw !== '' ? date('d-m-Y', strtotime($fechaInicioRaw)) : date('d-m-Y');
                $fechaEntregaRaw = trim((string)($formData['f_arr_fecha_entrega'] ?? ''));
                $fechaEntrega = $fechaEntregaRaw !== '' ? date('d-m-Y', strtotime($fechaEntregaRaw)) : $fechaInicio;
                $duracion = max(1, (int)($formData['f_arr_duracion'] ?? 12));
                $fechaTerminoTs = strtotime(($fechaInicioRaw !== '' ? $fechaInicioRaw : date('Y-m-d')) . " +{$duracion} months");
                $fechaTermino = $fechaTerminoTs ? date('d-m-Y', $fechaTerminoTs) : 'al vencimiento del plazo pactado';

                $rentaNum = max(1, (int)($formData['f_arr_renta'] ?? ($formData['renta_clp'] ?? 650000)));
                $rentaFmt = '$' . number_format($rentaNum, 0, ',', '.');
                $rentaPal = self::montoEnPalabras($rentaNum);
                $serviciosFijos = trim((string)($formData['f_arr_servicios_fijos'] ?? ''));

                $garNum = max(0, (int)($formData['f_arr_garantia'] ?? $rentaNum));
                $garFmt = '$' . number_format($garNum, 0, ',', '.');
                $garPal = self::montoEnPalabras($garNum);

                $diaPago = max(1, min(31, (int)($formData['f_arr_dia_pago'] ?? 5)));
                $bancoPago = trim((string)($formData['f_arr_banco_pago'] ?? ''));
                $emailComp = trim((string)($formData['f_arr_email_comprobante'] ?? ($formData['parte_a_email'] ?? '')));
                $reajuste = trim((string)($formData['f_arr_reajuste'] ?? 'anual conforme a la variacion del Indice de Precios al Consumidor (IPC)'));
                $reajusteDet = trim((string)($formData['f_arr_reajuste_detalle'] ?? ''));
                $multaMora = trim((string)($formData['f_arr_multa_mora'] ?? '0,5 Unidades de Fomento (UF) por cada dia de retraso hasta el pago efectivo'));
                $multaRestitucion = trim((string)($formData['f_arr_multa_restitucion'] ?? '5% de la ultima renta mensual por cada dia o fraccion de dia de atraso en la restitucion'));
                $mascotas = trim((string)($formData['f_arr_mascotas'] ?? 'Estan permitidas mascotas, debiendo el arrendatario evitar danos o deterioros y responder integramente por cualquier gasto de reparacion que ocasionen'));
                $plazoObsActa = trim((string)($formData['f_arr_plazo_obs_acta'] ?? '30 dias corridos'));
                $corredor = trim((string)($formData['f_arr_corredor'] ?? ''));
                $avalArr = trim((string)($formData['f_arr_aval'] ?? ''));
                $dicomEnabled = !isset($formData['f_arr_dicom']) || $formData['f_arr_dicom'] === '1';
                $ventaEnabled = ($formData['f_arr_venta_enabled'] ?? '0') === '1';

                $titulosTxt = '';
                if ($rolSii !== '') $titulosTxt .= " Rol de Avaluo Fiscal SII N° {$rolSii}.";
                if ($cbrInsc !== '') $titulosTxt .= " Sus titulos de dominio rolan inscritos a {$cbrInsc}.";

                self::printClause($pdf, 'PRIMERO: PROPIEDAD Y TITULOS DE DOMINIO', "El Arrendador declara bajo fe de juramento ser dueno o poseedor legitimo y habilitado del inmueble ubicado en {$dir}.{$titulosTxt}");
                self::printClause($pdf, 'SEGUNDO: ARRIENDO Y DESTINO DEL INMUEBLE', "En este acto y mediante el presente instrumento, el Arrendador da en arrendamiento al Arrendatario, quien acepta para si, la propiedad singularizada en la clausula precedente. El Arrendatario se obliga y compromete a destinar el inmueble a un uso {$destino}, quedando regido por la Ley N° 18.101, sus reglamentos, la Ley N° 21.461 y las normas aplicables del Codigo Civil.");
                self::printClause($pdf, 'TERCERO: DURACION, ENTREGA MATERIAL Y RENOVACION', "El presente contrato tendra una vigencia inicial de {$duracion} meses, contados desde el {$fechaInicio} y finalizando el {$fechaTermino}, verificandose la entrega material del inmueble el dia {$fechaEntrega} en perfecto estado de aseo y conservacion, conocido y aceptado por los contratantes. Las partes acuerdan que el arrendamiento se renovara tacita y sucesivamente por periodos iguales, a menos que cualquiera de ellas comunique a la otra su deseo de ponerle termino mediante carta certificada, aviso escrito fehaciente o desahucio judicial con a lo menos 60 dias corridos de anticipacion a la fecha de vencimiento.");
                self::printClause($pdf, 'CUARTO: RESTITUCION DEL INMUEBLE Y CLAUSULA PENAL MORATORIA', "La restitucion del inmueble arrendado debera efectuarse al termino del contrato, sin mas tramites y sin necesidad de requerimiento previo, poniendolo el Arrendatario a disposicion del Arrendador en perfecto estado, sin mas desgaste que el normal de su propio uso, libre de todo ocupante y entregando las llaves conjuntamente con los recibos que acrediten el pago de los consumos domiciliarios y gastos comunes hasta el ultimo dia de ocupacion material. En caso de mora o simple retardo en la restitucion, el Arrendatario debera pagar a titulo de clausula penal moratoria avaluada anticipadamente una suma equivalente a {$multaRestitucion}, sin perjuicio de las acciones judiciales de lanzamiento.");
                $txtBanco = $bancoPago !== '' ? " mediante deposito o transferencia electronica a {$bancoPago}" : " mediante transferencia electronica a la cuenta informada por el Arrendador";
                $txtEmailComp = $emailComp !== '' ? "; el Arrendatario debera enviar cada comprobante de transferencia al correo {$emailComp}" : "";
                $txtServ = $serviciosFijos !== '' ? " (adicionales pactados: {$serviciosFijos})" : "";
                self::printClause($pdf, 'QUINTO: RENTA, CUENTA BANCARIA Y ENVIO DE COMPROBANTE', "El canon o renta mensual de arrendamiento sera la suma de {$rentaFmt} ({$rentaPal}){$txtServ}, que debera pagarse por mesadas anticipadas hasta el dia {$diaPago} de cada mes{$txtBanco}{$txtEmailComp}.");
                $txtReajDet = $reajusteDet !== '' ? " Estipulacion especial de reajuste: {$reajusteDet}." : "";
                self::printClause($pdf, 'SEXTO: REAJUSTABILIDAD DE LA RENTA', "La renta de arrendamiento se reajustara de manera {$reajuste}.{$txtReajDet}");
                self::printClause($pdf, 'SEPTIMO: CONSUMOS BASICOS Y GASTOS COMUNES', "El Arrendatario estara obligado a pagar integramente y dentro de plazo todos los consumos de energia electrica, agua potable, gas, internet/telefonia, extraccion de basura y gastos comunes ordinarios segun corresponda al inmueble arrendado, debiendo exhibir o remitir los comprobantes de pago al dia cada vez que el Arrendador lo solicite.");
                self::printClause($pdf, 'OCTAVO: MULTAS POR MORA Y PROCEDIMIENTO MONITORIO (LEY N° 21.461)', "El simple retardo en el pago de la renta o servicios mas alla del plazo estipulado hara incurrir al Arrendatario en una multa en favor del Arrendador ascendente a {$multaMora}, constituyendolo en mora de pleno derecho. El retardo de diez dias en el pago dara derecho al Arrendador para hacer cesar inmediatamente el contrato en la forma prescrita por la Ley. Las partes se someten expresamente al procedimiento monitorio de cobro de rentas, gastos comunes, cuentas basicas y restitucion consagrado en la Ley N° 21.461 y Ley N° 18.101.");
                self::printClause($pdf, 'NOVENO: PROHIBICIONES EXPRESAS Y REGULACION DE MASCOTAS', "Queda prohibido al Arrendatario: a) Subarrendar o ceder a cualquier titulo, total o parcialmente, la propiedad arrendada; b) Hacer variaciones o modificaciones estructurales en la propiedad, causar molestias a los vecinos o introducir materiales explosivos, inflamables o de mal olor; c) Destinar el inmueble a un objeto distinto al pactado; d) Imputar la garantia al pago de rentas de arrendamiento u otros pagos, ni aun tratandose del ultimo mes de arriendo. La infraccion de cualquiera de estas prohibiciones importara una multa equivalente a hasta tres meses de renta a favor del Arrendador, sin perjuicio del termino anticipado. En cuanto a mascotas: {$mascotas}.");
                self::printClause($pdf, 'DECIMO: OBLIGACIONES DE CONSERVACION, LLAVES, ARTEFACTOS Y VISITAS', "Se obliga el Arrendatario a: a) Mantener en perfecto estado y funcionamiento las llaves de artefactos, llaves de paso, valvulas, flotadores, enchufes, timbres e interruptores de la instalacion electrica, reparandolos o cambiandolos por su cuenta; b) Conservar la propiedad en perfecto estado de aseo y conservacion; c) Dar las facilidades necesarias para que el Arrendador o quien lo represente pueda visitar el inmueble previa coordinacion; d) Suscribir el inventario que da cuenta del estado de la propiedad, sus instalaciones y artefactos.");
                self::printClause($pdf, 'DECIMO PRIMERO: REPARACIONES LOCATIVAS VS. REPARACIONES NECESARIAS', "Seran de cargo del Arrendatario todas las reparaciones y reposiciones locativas que fuere menester efectuar en el inmueble, incluyendo vidrios, pisos, paredes, cielos, pinturas, revestimientos, cerraduras e instalaciones electricas menores, salvo aquellas provocadas por causas ajenas al cuidado y uso para el que fue destinado, tales como catastrofes naturales. El Arrendatario no respondera por danos estructurales derivados de incendios fortuitos, inundaciones, filtraciones o roturas de canerias matrices, siendo las mejoras y reparaciones necesarias de cargo del Arrendador.");
                self::printClause($pdf, 'DECIMO SEGUNDO: MEJORAS A LA PROPIEDAD', "El Arrendador no tendra obligacion de hacer mejoras en el inmueble arrendado. Las que efectue el Arrendatario por cuenta propia quedaran en beneficio de la propiedad desde que sean ejecutadas, sin que el Arrendador deba pagar suma alguna por ellas, cualquiera sea su monto, caracter o naturaleza, sin perjuicio de poder convenirse otra norma por escrito.");
                self::printClause($pdf, 'DECIMO TERCERO: GARANTIA DE ARRIENDO, REAJUSTE Y DEVOLUCION', "A fin de garantizar la conservacion de la propiedad y su restitucion en el mismo estado en que se recibe, la devolucion de las especies inventariadas, el pago de perjuicios y deterioros y el fiel cumplimiento del contrato, el Arrendatario entrega en garantia la suma de {$garFmt} ({$garPal}), la que se reajustara en la misma proporcion que la renta. El Arrendador se obliga a restituirla dentro de los 30 dias siguientes a la entrega material a su satisfaccion, quedando autorizado para descontar el valor de deterioros imputables al Arrendatario y cuentas impagas de servicios o gastos comunes.");
                if ($dicomEnabled) {
                    self::printClause($pdf, 'DECIMO CUARTO: INFORME COMERCIAL (SICOM / DICOM — LEY N° 19.628 / 21.719)', "Con el objeto de dar cumplimiento a la normativa vigente sobre proteccion de datos personales, el Arrendatario faculta al Arrendador o al administrador del inmueble para dar a conocer la morosidad efectiva en el pago de las rentas de arrendamiento, gastos comunes y consumos del inmueble arrendado en registros comerciales (SICOM / DICOM).");
                }
                self::printClause($pdf, 'DECIMO QUINTO: ACTA DE ENTREGA E INVENTARIO', "Formaran parte integrante del presente contrato el Acta de Entrega y el Inventario que suscriban las partes al momento de la entrega fisica del inmueble. En caso de haberse omitido observaciones al recibir la propiedad, el Arrendatario dispondra de un plazo de {$plazoObsActa} desde la fecha de vigencia inicial para presentar por escrito un listado de observaciones verificables en duplicado; transcurrido dicho plazo sin formularlas, se entendera recibida la propiedad a entera y total satisfaccion.");
                if ($corredor !== '') {
                    self::printClause($pdf, 'INTERMEDIACION DE CORRETAJE DE PROPIEDADES', "Las partes declaran que en esta negociacion ha actuado como corredor de propiedades {$corredor}, segun los terminos y comisiones acordados entre los contratantes.");
                }
                if ($ventaEnabled) {
                    self::printClause($pdf, 'VENTA DEL INMUEBLE Y TERMINO ANTICIPADO', "La parte arrendataria declara conocer y aceptar que la propiedad objeto del presente contrato podra encontrarse o ponerse en proceso de venta, obligandose a permitir y facilitar su visita por potenciales compradores, corredores y tasadores previa coordinacion con al menos 24 horas de anticipacion y en horarios razonables. En caso de concretarse la compraventa y requerirse su entrega material al comprador, la parte arrendadora podra poner termino anticipado al contrato mediante aviso escrito dirigido a la parte arrendataria con a lo menos 90 dias corridos de anticipacion a la fecha de restitucion.");
                }
                if ($avalArr !== '') {
                    self::printClause($pdf, 'FIADOR, AVAL Y CODEUDOR SOLIDARIO', "Comparece como fiador, aval y codeudor solidario {$avalArr}, quien se constituye en responsable solidario de todas las obligaciones pecuniarias, rentas, gastos comunes, consumos basicos, multas, clausulas penales y deterioros emanados del presente contrato hasta la restitucion efectiva del inmueble, con renuncia expresa a los beneficios de orden y excursion.");
                }
                self::printClause($pdf, 'DOMICILIO, EJEMPLARES Y FIRMA ELECTRONICA (LEY N° 19.799)', "Para todos los efectos legales derivados del presente instrumento, las partes fijan domicilio en la comuna de ubicacion del inmueble y se someten a la competencia de sus Tribunales Ordinarios de Justicia. El presente instrumento se otorga electronicamente conforme a la Ley N° 19.799, quedando un ejemplar integro de igual tenor y fecha a disposicion de cada parte.");
                break;

            case 'promesa-compraventa-inmueble':
                $propDir = $formData['f_propiedad_dir'] ?? ($formData['propiedad_direccion'] ?? 'Inmueble individualizado en los antecedentes');
                $propCbr = $formData['f_prop_cbr'] ?? 'Inscripcion de dominio vigente ante el Conservador de Bienes Raices competente';
                $propRol = $formData['f_prop_rol'] ?? 'Rol de Avaluo Fiscal SII vigente';
                $precioProm = $formData['f_precio_total'] ?? 'Precio total convenido entre las partes';
                $arrasProm = $formData['f_arras'] ?? '10% del precio total en senal de garantia';
                $formaProm = $formData['f_forma_pago'] ?? 'Contado con fondos propios mediante vale vista bancario o credito hipotecario';
                $fechaLim = !empty($formData['f_fecha_limite']) ? date('d-m-Y', strtotime((string)$formData['f_fecha_limite'])) : '90 dias corridos desde la suscripcion';
                $multaProm = $formData['f_multa_penal'] ?? '10% del precio total convenido';
                $entregaProm = $formData['f_entrega_inmueble'] ?? 'Contra inscripcion de dominio a nombre del comprador en el CBR';
                $gastosProm = $formData['f_gastos_cbr'] ?? 'Gastos de notaria por mitades; inscripcion en CBR de cargo del comprador';

                self::printClause($pdf, 'PRIMERO: DEL INMUEBLE Y TITULOS DE DOMINIO (ART. 1554 CODIGO CIVIL)', "El Promitente Vendedor declara ser dueno exclusivo del inmueble ubicado en {$propDir}, inscrito a {$propCbr}, Rol de Avaluo Fiscal SII N° {$propRol}, el cual promete vender como especie o cuerpo cierto, libre de hipotecas, gravamenes, prohibiciones y embargos al momento de suscribirse la escritura definitiva.");
                self::printClause($pdf, 'SEGUNDO: PROMESA DE COMPRAVENTA Y PRECIO DETERMINADO', "Por el presente instrumento, el Promitente Vendedor promete vender, ceder y transferir, y el Promitente Comprador promete comprar, aceptar y adquirir para si el inmueble singularizado en la clausula primera en el precio total y unico de {$precioProm}.");
                self::printClause($pdf, 'TERCERO: ARRAS EN GARANTIA Y FORMA DE PAGO DEL SALDO', "Como garantia de seriedad y arras (Art. 1803 Codigo Civil), se establece la suma de {$arrasProm}. El saldo de precio se pagara mediante: {$formaProm}, sujeto a instrucciones notariales de entrega contra inscripcion vigente.");
                self::printClause($pdf, 'CUARTO: PLAZO DETERMINADO Y CONDICION DE TITULOS', "La escritura publica definitiva de compraventa se otorgara a mas tardar con fecha {$fechaLim}, sujeta a la condicion de encontrarse los titulos de dominio ajustados a derecho y libres de reparos legales.");
                self::printClause($pdf, 'QUINTO: ENTREGA MATERIAL Y GASTOS DE ESCRITURACION', "La entrega material del inmueble desocupado se efectuara: {$entregaProm}. Regimen de gastos e impuestos: {$gastosProm}.");
                self::printClause($pdf, 'SEXTO: CLAUSULA PENAL COMPENSATORIA TASADA (ART. 1535 CC)', "Si cualquiera de las partes se desistiera injustificadamente o no concurriere a firmar la escritura definitiva dentro del plazo convenido, pagara a la parte cumplidora a titulo de avaluacion anticipada de perjuicios la multa de {$multaProm}, sin perjuicio del derecho a exigir el cumplimiento forzado.");
                self::printClause($pdf, 'SEPTIMO: DOMICILIO, COMPETENCIA Y VALIDEZ PRIVADA', "Conforme al Art. 1554 del Codigo Civil, la presente promesa consta por escrito y contiene todas las especificaciones del contrato prometido. Las partes fijan domicilio en Santiago y prorrogan competencia ante sus Tribunales Ordinarios.");
                break;

            case 'acta-entrega-llaves-e-inventario':
                $modActa = $formData['f_acta_modalidad'] ?? 'opcion_a';
                $dirActa = $formData['direccion'] ?? ($formData['f_acta_direccion'] ?? 'Av. Providencia 1234, Depto 402, Santiago');
                $llaves = $formData['llaves'] ?? ($formData['f_acta_llaves'] ?? '3 juegos de llaves');
                $luz = $formData['luz'] ?? ($formData['f_acta_luz'] ?? '14.850 kWh');
                $agua = $formData['agua'] ?? ($formData['f_acta_agua'] ?? '1.230 m3');
                $gas = $formData['gas'] ?? ($formData['f_acta_gas'] ?? '450 m3');
                $estado = $formData['estado'] ?? ($formData['f_acta_estado'] ?? 'Buen estado de conservacion general');
                $inv = $formData['inventario'] ?? ($formData['f_acta_inventario'] ?? 'Artefactos y bienes incluidos');

                self::printClause($pdf, 'SECCION PRIMERA: CONSTANCIA MATERIAL DEL INMUEBLE', "Las partes dejan constancia de la comparecencia y entrega material del inmueble de {$dirActa}.");
                self::printClause($pdf, 'SECCION SEGUNDA: LLAVES Y LECTURAS DE SUMINISTROS', "Entrega de llaves: {$llaves}. Lecturas oficiales: Electricidad: {$luz} | Agua Potable: {$agua} | Gas: {$gas}. Consumos anteriores cancelados.");

                if ($modActa === 'opcion_b') {
                    // Opción B: Recepción Provisoria con Snag List (5 Secciones)
                    $snag = $formData['snag_list'] ?? ($formData['f_acta_snag_list'] ?? 'Observaciones menores registradas');
                    $plazoSub = $formData['plazo_subsanar'] ?? ($formData['f_acta_plazo_subsanar'] ?? '10 dias corridos');

                    self::printClause($pdf, 'SECCION TERCERA: LISTA DETALLADA DE OBSERVACIONES (SNAG LIST)', "Se constatan de mutuo acuerdo los siguientes detalles menores pendientes de subsanar: {$snag}.");
                    self::printClause($pdf, 'SECCION CUARTA: COMPROMISO Y PLAZO DE SUBSANACION', "El Propietario se compromete a reparar a su costo los detalles indicados dentro de {$plazoSub}.");
                    self::printClause($pdf, 'SECCION QUINTA: CONVERSION EN RECEPCION DEFINITIVA', "Subsanadas las observaciones a conformidad, la recepcion se entendera definitiva de pleno derecho.");
                } else if ($modActa === 'opcion_c') {
                    // Opción C: Desocupación y Restitución Final con Liquidación de Garantía (5 Secciones)
                    $garOrig = !empty($formData['garantia_original']) ? '$' . number_format($formData['garantia_original'], 0, ',', '.') . ' CLP' : '$650.000 CLP';
                    $descMonto = !empty($formData['descuentos_monto']) ? '$' . number_format($formData['descuentos_monto'], 0, ',', '.') . ' CLP' : '$50.000 CLP';
                    $saldoGar = !empty($formData['saldo_garantia']) ? '$' . number_format($formData['saldo_garantia'], 0, ',', '.') . ' CLP' : '$600.000 CLP';
                    $plazoDev = $formData['plazo_devolucion'] ?? ($formData['f_acta_plazo_devolucion'] ?? 'Dentro de 15 dias habiles');

                    self::printClause($pdf, 'SECCION TERCERA: ESTADO DE SALIDA Y DESOCUPACION', "Se constata la restitucion material del bien desocupado de moradores. Estado de salida: {$estado}. Inventario: {$inv}.");
                    self::printClause($pdf, 'SECCION CUARTA: LIQUIDACION DE GARANTIA DE ARRIENDO', "Garantia original: {$garOrig}. Descuentos acordados por cuentas o reparaciones: {$descMonto}. SALDO LIQUIDO A RESTITUIR AL ARRENDATARIO: {$saldoGar}. Plazo: {$plazoDev}.");
                    self::printClause($pdf, 'SECCION QUINTA: FINIQUITO RECIPROCO DE ARRENDAMIENTO', "Con el pago del saldo de garantia y la restitucion, las partes se otorgan mutuo finiquito liberatorio de toda obligacion derivada del arriendo.");
                } else {
                    // Opción A: Notarial Inmobiliaria Exhaustiva (6 Secciones - Recomendado)
                    self::printClause($pdf, 'SECCION TERCERA: ESTADO DE CONSERVACION DETALLADO POR RECINTOS', "Inspeccion por recintos (living, dormitorios, banos, cocina y pisos): {$estado}.");
                    self::printClause($pdf, 'SECCION CUARTA: TABLA DE INVENTARIO DE ARTEFACTOS Y BIENES', "Bienes muebles y electrodomesticos incluidos en perfecto estado de funcionamiento: {$inv}.");
                    self::printClause($pdf, 'SECCION QUINTA: DEBER DE CUSTODIA Y MANTENCION', "El Arrendatario se compromete al cuidado diligente y reparaciones locativas que legalmente procedan.");
                    self::printClause($pdf, 'SECCION SEXTA: FIRMA DE CONFORMIDAD Y VALIDEZ LEGAL', "Las partes suscriben la presente acta en senal de plena conformidad como anexo vinculante del contrato de arrendamiento (Ley N° 19.799).");
                }
                break;

            case 'finiquito-laboral-mutuo-acuerdo':
                $modFini = $formData['f_fini_modalidad'] ?? 'opcion_a';
                $cargo = $formData['cargo'] ?? ($formData['f_cargo'] ?? 'Analista de Operaciones');
                $causal = $formData['causal'] ?? ($formData['f_causal'] ?? 'Art. 159 N° 1 Mutuo acuerdo de las partes');
                $fechaInicio = $formData['fecha_inicio'] ?? ($formData['f_fini_fecha_inicio'] ?? '01-03-2023');
                $fechaTermino = $formData['fecha_termino'] ?? ($formData['f_fecha_termino'] ?? date('d-m-Y'));
                $totalLiq = !empty($formData['monto_total']) ? '$' . number_format($formData['monto_total'], 0, ',', '.') . ' CLP' : '$1.450.000 CLP';
                $diasPend = !empty($formData['dias_pendientes']) ? '$' . number_format($formData['dias_pendientes'], 0, ',', '.') . ' CLP' : '$450.000 CLP';
                $feriado = !empty($formData['feriado_proporcional']) ? '$' . number_format($formData['feriado_proporcional'], 0, ',', '.') . ' CLP' : '$380.000 CLP';
                $indemn = !empty($formData['indemnizacion']) ? '$' . number_format($formData['indemnizacion'], 0, ',', '.') . ' CLP' : '$620.000 CLP';
                $formaPago = $formData['forma_pago'] ?? ($formData['f_fini_forma_pago'] ?? 'Transferencia electronica');
                $cuenta = $formData['cuenta'] ?? ($formData['f_fini_cuenta'] ?? 'Cuenta bancaria personal');

                self::printClause($pdf, 'PRIMERO: ANTECEDENTES Y RELACION LABORAL', "El Trabajador presto servicios subordinados y dependientes para el Empleador desde el {$fechaInicio}, desempenando las labores de {$cargo}.");
                self::printClause($pdf, 'SEGUNDO: CESE Y CAUSAL DE TERMINO', "Las partes convienen poner termino formal y definitivo a la relacion laboral con fecha {$fechaTermino}, por la causal del {$causal} del Codigo del Trabajo.");
                self::printClause($pdf, 'TERCERO: LIQUIDACION DE PRESTACIONES Y HABERES', "El Empleador liquida los siguientes haberes finales: a) Remuneraciones pendientes: {$diasPend}; b) Feriado proporcional adeudado: {$feriado}; c) Indemnizacion voluntaria o pactada: {$indemn}. TOTAL LIQUIDO A PAGAR: {$totalLiq}.");
                self::printClause($pdf, 'CUARTO: PAGO EFECTIVO Y RECEPCION CONFORME', "El Trabajador declara recibir conforme a su entera satisfaccion el monto total liquidado mediante {$formaPago} en {$cuenta}, declarando que dicha suma cubre integro todo haber.");

                if ($modFini === 'opcion_b') {
                    // Blindaje Corporativo / Ley Bustos y Prevención de Riesgos
                    self::printClause($pdf, 'QUINTO: CUMPLIMIENTO PREVISIONAL INTEGRO (LEY BUSTOS N° 19.631)', "El Empleador acredita haber integrado y pagado la totalidad de las imposiciones y cotizaciones de seguridad social devengadas (AFP, Salud y Seguro de Cesantia AFC) hasta el ultimo dia del mes precedente al termino, dando integro cumplimiento al articulo 162 del Codigo del Trabajo.");
                    self::printClause($pdf, 'SEXTO: DECLARACION DE ACCIDENTES Y ENFERMEDADES (LEY N° 16.744)', "El Trabajador declara que durante la vigencia del contrato no sufrio accidentes laborales ni contrajo enfermedades profesionales, cumpliendo el Empleador su deber de seguridad y provision de EPP (Art. 184 CdT).");
                    self::printClause($pdf, 'SEPTIMO: AMPLIO, COMPLETO Y RECIPROCO FINIQUITO', "Las partes declaran que nada se adeudan por concepto de remuneraciones, horas extras, feriados o indemnizaciones, otorgandose mutuamente el mas amplio, irrevocable y definitivo finiquito con valor de transaccion.");
                    self::printClause($pdf, 'OCTAVO: RENUNCIA EXPRESA DE ACCIONES JUDICIALES Y ADMINISTRATIVAS', "El Trabajador renuncia irrevocablemente a entablar cualquier demanda, reclamo o accion judicial o administrativa ante Tribunales o la Direccion del Trabajo.");
                    self::printClause($pdf, 'NOVENO: RATIFICACION OBLIGATORIA ANTE MINISTRO DE FE (ART. 177 CODIGO DEL TRABAJO)', "Este documento constituye constancia y acuerdo previo de termino; para producir pleno poder liberatorio conforme al articulo 177 del Codigo del Trabajo y Ley N° 21.389 (retencion de pensiones de alimentos si correspondiere), debera ratificarse ante Ministro de Fe o mediante firma digital en el portal Mi DT de la Direccion del Trabajo.");
                } else if ($modFini === 'opcion_c') {
                    // Transaccional Extrajudicial con Reserva de Derechos
                    $reserva = $formData['reserva_derechos'] ?? ($formData['f_fini_reserva_derechos'] ?? '');
                    self::printClause($pdf, 'QUINTO: NATURALEZA TRANSACCIONAL EXTRAJUDICIAL (ART. 2446 CODIGO CIVIL)', "El presente instrumento reviste el caracter de transaccion extrajudicial conforme al articulo 2446 del Codigo Civil, produciendo efecto de cosa juzgada en ultima instancia respecto de los rubros regulados.");
                    self::printClause($pdf, 'SEXTO: FINIQUITO RECIPROCO SOBRE MATERIAS NO CONTROVERTIDAS', "Las partes se otorgan recíproco finiquito respecto de todos los haberes y rubros laborales no objeto de reserva explícita.");
                    if (!empty(trim($reserva))) {
                        self::printClause($pdf, 'SEPTIMO: CONSTANCIA FORMAL DE RESERVA DE DERECHOS', "En conformidad a la doctrina uniforme de la Excma. Corte Suprema de Justicia, el Trabajador estipula la siguiente reserva expresa: \"{$reserva}\", tomando el Empleador conocimiento formal de la misma.");
                    } else {
                        self::printClause($pdf, 'SEPTIMO: RENUNCIA VOLUNTARIA DE ACCIONES', "El Trabajador no formula reserva de derechos alguna, declarandose plenamente satisfecho en todas sus acreencias.");
                    }
                    self::printClause($pdf, 'OCTAVO: RATIFICACION ANTE MINISTRO DE FE (ART. 177 CODIGO DEL TRABAJO)', "Conforme al Art. 177 del Codigo del Trabajo y Ley N° 21.389, para producir poder liberatorio pleno ante tribunales este instrumento debe ser ratificado en el portal Mi DT o ante Ministro de Fe competente.");
                } else {
                    // Opción A: Estándar Dirección del Trabajo (Portal Mi DT - 6 Cláusulas)
                    self::printClause($pdf, 'QUINTO: RENUNCIA MUTUA DE ACCIONES Y FINIQUITO DEFINITIVO', "El Trabajador otorga al Empleador el mas amplio, completo y definitivo finiquito, renunciando expresamente a cualquier accion, reclamo o demanda posterior por remuneraciones, cotizaciones o indemnizaciones de la relacion laboral.");
                    self::printClause($pdf, 'SEXTO: RATIFICACION OBLIGATORIA ANTE MINISTRO DE FE / MI DT (ART. 177 CDT)', "El presente acuerdo de finiquito sirve de respaldo entre las partes y, para producir efecto liberatorio definitivo conforme al Art. 177 del Codigo del Trabajo y Ley N° 21.389, debe ser ratificado electronicamente en el portal Mi DT con ClaveUnica o ante Notario / Inspector del Trabajo.");
                }
                break;

            case 'acuerdo-confidencialidad-nda':
                $proy = $formData['proyecto'] ?? ($formData['f_proyecto_nda'] ?? 'Evaluacion conjunta y desarrollo de plataforma tecnologica');
                $alcance = $formData['alcance'] ?? ($formData['f_nda_alcance'] ?? 'Codigo fuente, diagramas de sistemas, modelos de negocio, algoritmos y clientes');
                $vig = $formData['vigencia'] ?? ($formData['f_vigencia_nda'] ?? '2 anos desde la firma');
                $multa = $formData['multa'] ?? ($formData['f_multa_nda'] ?? '500 UF');
                $destrucc = $formData['destruccion'] ?? ($formData['f_nda_destruccion'] ?? 'Devolucion o destruccion certificada en 10 dias');
                $tribunales = $formData['tribunales'] ?? ($formData['f_nda_tribunales'] ?? 'Tribunales de Santiago');

                self::printClause($pdf, 'PRIMERO: PROPOSITO DEL ACUERDO Y ANTECEDENTES', "Las Partes celebran el presente acuerdo con el objeto de regular el intercambio y analisis de informacion reservada inherente a: {$proy}.");
                self::printClause($pdf, 'SEGUNDO: DEFINICION AMPLIA DE INFORMACION CONFIDENCIAL', "Se considerara Informacion Confidencial toda informacion tecnica, financiera, comercial y legal transmitida, incluyendo: {$alcance}, ademas de informes, prototipos y desarrollos derivados.");
                self::printClause($pdf, 'TERCERO: DEBER DE CUSTODIA, DILIGENCIA Y DATOS PERSONALES', "La Parte Receptora mantendra estricta reserva de la informacion empleando la mayor diligencia, usandola unicamente para el proposito convenido, sin reproducirla ni efectuar ingenieria inversa, y cumpliendo con las Leyes N° 19.628 y N° 21.719 sobre Proteccion de Datos Personales.");
                self::printClause($pdf, 'CUARTO: EXCEPCIONES AL DEBER DE CONFIDENCIALIDAD', "El deber de reserva no aplicara a informacion de dominio publico sin mediar infraccion, recibida legalmente de terceros sin restricciones, o que deba ser revelada por mandato imperativo de ley u orden judicial.");
                self::printClause($pdf, 'QUINTO: PROPIEDAD INTELECTUAL E INEXISTENCIA DE LICENCIA', "Toda la informacion confidencial continuara siendo propiedad exclusiva de la Parte Divulgante, sin que el presente instrumento constituya cesion, licencia o transferencia de propiedad intelectual o industrial.");
                self::printClause($pdf, 'SEXTO: VIGENCIA Y PROCEDIMIENTO DE DEVOLUCION O DESTRUCCION', "El deber de confidencialidad regira por {$vig}, subsistiendo indefinidamente para secretos industriales. A su termino, se procedera mediante: {$destrucc}.");
                self::printClause($pdf, 'SEPTIMO: CLAUSULA PENAL TASADA Y CONVENCIONAL DE PERJUICIOS', "En caso de contravencion o divulgacion indebida, la parte infractora pagara a la parte afectada, a titulo de clausula penal compensatoria tasada (Arts. 1535 y 1542 Codigo Civil, sin necesidad de acreditar perjuicios), la cantidad de {$multa}, sin perjuicio de medidas cautelares y mayores perjuicios.");
                self::printClause($pdf, 'OCTAVO: DOMICILIO, LEY APLICABLE Y JURISDICCION', "El contrato se rige por las leyes chilenas. Las Partes fijan domicilio en la ciudad de Santiago y se someten a la competencia de los {$tribunales}.");
                break;

            case 'prestacion-servicios-honorarios':
                $modServ = $formData['f_serv_modalidad'] ?? 'opcion_a';
                $servDesc = $formData['servicio_desc'] ?? ($formData['f_servicio_desc'] ?? 'Consultoria tecnica especializada y servicios profesionales');
                $honorario = !empty($formData['honorario']) ? '$' . number_format($formData['honorario'], 0, ',', '.') . ' CLP' : '$1.250.000 CLP';
                $retencion = $formData['retencion'] ?? ($formData['f_retencion'] ?? 'Con retencion legal por Mandante');
                $formaPago = $formData['forma_pago'] ?? ($formData['f_serv_forma_pago'] ?? 'Dentro de 5 dias habiles contra entrega de BHE');
                $avisoPrevio = $formData['aviso_previo'] ?? ($formData['f_serv_aviso_previo'] ?? '30 dias corridos de anticipacion');

                self::printClause($pdf, 'PRIMERO: OBJETO Y ENCARGO PROFESIONAL', "El Mandante encomienda al Profesional, quien acepta y se obliga a ejecutar con estricta sujecion al Codigo Civil, los siguientes servicios: {$servDesc}.");
                self::printClause($pdf, 'SEGUNDO: HONORARIOS Y REGIMEN TRIBUTARIO (LEY N° 21.133)', "Por la prestacion integra de los servicios, el Mandante pagara la suma de {$honorario} brutos. Forma de pago: {$formaPago}, previa entrega de la Boleta de Honorarios Electronica (BHE). Regimen tributario: {$retencion}, aplicandose el porcentaje de retencion progresiva vigente conforme a la Ley N° 21.133 (Art. 74 N° 2 LIR).");

                if ($modServ === 'opcion_b') {
                    // Opción B: Por Hito / Proyecto Cerrado (7 Cláusulas)
                    $hitos = $formData['hitos'] ?? ($formData['f_serv_hitos_detalle'] ?? 'Fases aprobadas por escrito');
                    $garantia = $formData['garantia'] ?? ($formData['f_serv_garantia_tecnica'] ?? '60 dias de soporte correctivo');

                    self::printClause($pdf, 'TERCERO: FASES, ENTREGABLES Y RECEPCION CONFORME', "Los servicios se estructuran bajo hitos verificables: {$hitos}. Cada hito se considerara recibido tras la aprobacion escrita formal del Mandante dentro de 5 dias habiles.");
                    self::printClause($pdf, 'CUARTO: GARANTIA TECNICA Y SOPORTE POST-ENTREGA', "El Profesional garantiza la estabilidad y operatividad tecnica de los entregables: {$garantia}.");
                    self::printClause($pdf, 'QUINTO: PROPIEDAD INTELECTUAL EXCLUSIVA DEL MANDANTE', "Una vez satisfechos los honorarios del proyecto, la titularidad patrimonial sobre todos los entregables, codigos, informes y disenos pertenecera íntegra al Mandante (Ley N° 17.336).");
                    self::printClause($pdf, 'SEXTO: DEBER PERPETUO DE CONFIDENCIALIDAD', "El Profesional mantendra estricta reserva de toda informacion tecnica y estrategica del Mandante, no pudiendo divulgarla a terceros.");
                    self::printClause($pdf, 'SEPTIMO: TERMINO ANTICIPADO Y TRIBUNALES', "Cualquiera de las partes podra rescindir el contrato con {$avisoPrevio}, liquidando los hitos finalizados. Las partes prorrogan competencia en los Tribunales Ordinarios de Santiago.");
                } else if ($modServ === 'opcion_c') {
                    // Opción C: SLA Corporativo / Servicios Continuos con Penalizaciones (9 Cláusulas)
                    $slaTiempo = $formData['sla_tiempo'] ?? ($formData['f_serv_sla_tiempo'] ?? 'Critico: 2h / Normal: 24h');
                    $slaMulta = $formData['sla_multa'] ?? ($formData['f_serv_sla_multa'] ?? 'Descuento 2% por hora de retraso');
                    $slaSeguro = $formData['sla_seguro'] ?? ($formData['f_serv_sla_seguro'] ?? 'Sustitucion en 5 dias y resguardo patrimonial');

                    self::printClause($pdf, 'TERCERO: ACUERDOS DE NIVEL DE SERVICIO (SLA)', "El Profesional asegura los siguientes estandares de disponibilidad y tiempos de respuesta: {$slaTiempo}.");
                    self::printClause($pdf, 'CUARTO: AUDITORIA DE CALIDAD Y PENALIZACIONES', "El Mandante auditara mensualmente los SLA. En caso de incumplimiento imputable al Profesional, se aplicara la siguiente sancion deducible: {$slaMulta}.");
                    self::printClause($pdf, 'QUINTO: CONTINUIDAD OPERATIVA Y SUSTITUCION DE PERSONAL', "El Profesional garantiza personal calificado para el servicio: {$slaSeguro}.");
                    self::printClause($pdf, 'SEXTO: AUTONOMIA TECNICA E INDEPENDENCIA PATRIMONIAL', "El Profesional ejecutara sus labores con sus propios medios materiales, respondiendo de sus dependientes sin vinculo laboral con el Mandante.");
                    self::printClause($pdf, 'SEPTIMO: PROPIEDAD INTELECTUAL Y SECRETO INDUSTRIAL', "Todos los desarrollos generados corresponderan exclusivamente al Mandante bajo las Leyes 17.336 y 19.039.");
                    self::printClause($pdf, 'OCTAVO: VIGENCIA Y RESCISION UNILATERAL', "El contrato tendra vigencia continuada, pudiendo terminarse con {$avisoPrevio} o ipso facto ante fallas SLA graves.");
                    self::printClause($pdf, 'NOVENO: DOMICILIO Y JURISDICCION CIVIL', "Las partes fijan domicilio convencional en Santiago y se someten a sus Juzgados Civiles.");
                } else {
                    // Opción A: Civil Profesional con Blindaje Anti-Laboralidad (8 Cláusulas - Recomendado)
                    self::printClause($pdf, 'TERCERO: EXCLUSION CATEGORICA DE SUBORDINACION Y DEPENDENCIA', "Las partes declaran que el presente contrato es estrictamente civil (Art. 2006 Codigo Civil), careciendo de subordinacion: el Profesional goza de libertad horaria, sin fiscalizacion superior jerarquica, con plena autonomia tecnica y sin exclusividad.");
                    self::printClause($pdf, 'CUARTO: PROVISION DE MEDIOS E INDEMNIDAD LABORAL', "El Profesional operara con sus propios equipos, software y herramientas, no existiendo derecho a feriado legal, asignaciones ni cotizaciones de seguridad social patronales.");
                    self::printClause($pdf, 'QUINTO: PROPIEDAD INTELECTUAL DE LOS ENTREGABLES', "Los entregables, informes, creaciones tecnicas y codigos elaborados perteneceran en forma exclusiva al Mandante al satisfacer los honorarios (Ley 17.336).");
                    self::printClause($pdf, 'SEXTO: CONFIDENCIALIDAD Y SECRETO PROFESIONAL', "El Profesional mantendra estricta reserva de todos los datos y antecedentes a los que tenga acceso, subsistiendo este deber por un minimo de 3 anos tras su cese.");
                    self::printClause($pdf, 'SEPTIMO: VIGENCIA Y DESAHUCIO CIVIL ANTICIPADO', "Cualquiera de las partes podra poner termino anticipado al contrato sin expresion de causa mediante aviso escrito previo de {$avisoPrevio}.");
                    self::printClause($pdf, 'OCTAVO: DOMICILIO Y JURISDICCION', "Para todos los efectos legales, las partes fijan domicilio en la ciudad de Santiago y prorrogan competencia en sus Tribunales Ordinarios en lo Civil.");
                }
                break;

            case 'contrato-individual-trabajo':
                $modJornada = $formData['f_trab_modalidad_jornada'] ?? 'ordinaria';
                $nacTrab = $formData['f_trab_nacionalidad'] ?? 'Chilena';
                $fechaNacTrab = $formData['f_trab_fecha_nac'] ?? '';
                $estCivilTrab = $formData['f_trab_estado_civil'] ?? 'Soltero/a';
                $profTrab = $formData['f_trab_profesion'] ?? 'Profesional / Técnico';
                $procTrab = $formData['f_trab_procedencia'] ?? '';

                $cargo = $formData['cargo'] ?? ($formData['f_trab_cargo'] ?? 'Desarrollador Full Stack / Consultor TI');
                $lugar = $formData['lugar'] ?? ($formData['f_trab_lugar'] ?? 'Las Condes, Santiago');
                $funciones = $formData['f_trab_funciones'] ?? 'Diseno, ejecucion y mantencion operativa de tareas inherentes al cargo y funciones conexas.';
                $sueldoNum = (int)($formData['sueldo'] ?? ($formData['f_trab_sueldo'] ?? 1200000));
                $sueldo = '$' . number_format($sueldoNum, 0, ',', '.') . ' CLP (' . self::montoEnPalabras($sueldoNum) . ')';
                $grat = $formData['gratificacion'] ?? ($formData['f_trab_gratificacion'] ?? 'Artículo 50 (25% mensual con tope 4,75 IMM)');
                $colacionNum = (int)($formData['colacion'] ?? ($formData['f_trab_colacion_monto'] ?? 60000));
                $colacion = '$' . number_format($colacionNum, 0, ',', '.') . ' CLP';
                $movilNum = (int)($formData['movilizacion'] ?? ($formData['f_trab_movilizacion_monto'] ?? 40000));
                $movil = '$' . number_format($movilNum, 0, ',', '.') . ' CLP';
                $otrosBenef = trim((string)($formData['f_trab_otros_beneficios'] ?? ''));
                $diaPago = $formData['f_trab_dia_pago'] ?? 'Último día hábil de cada mes';
                $bancoDatos = $formData['f_trab_banco_datos'] ?? 'Transferencia electrónica a cuenta del Trabajador';
                $afp = $formData['f_trab_afp'] ?? 'AFP correspondiente';
                $salud = $formData['f_trab_salud'] ?? 'FONASA / ISAPRE';
                $jornada = $formData['jornada'] ?? ($formData['f_trab_horas_sem'] ?? '40 horas semanales distribuidas de lunes a viernes');
                $colacionTiempo = $formData['f_trab_colacion_tiempo'] ?? '60 minutos diarios';
                $asistenciaSist = $formData['f_trab_asistencia_sist'] ?? 'Reloj control digital con registro biometrico autorizado por la DT';
                $duracion = $formData['duracion'] ?? ($formData['f_trab_duracion_tipo'] ?? 'Indefinida');
                $fechaInicio = !empty($formData['f_trab_fecha_inicio']) ? $formData['f_trab_fecha_inicio'] : date('Y-m-d');
                $fechaTermino = $formData['f_trab_fecha_termino'] ?? '';
                $plazoCausal = $formData['f_trab_plazo_causal'] ?? '1_ANO';
                $riohsMode = $formData['f_trab_riohs'] ?? 'ENTREGA';

                $indivDetalle = "Nacionalidad {$nacTrab}" . ($fechaNacTrab ? ", nacido(a) el {$fechaNacTrab}" : "") . ", estado civil {$estCivilTrab}, profesión u oficio {$profTrab}" . ($procTrab ? ", procedente de {$procTrab}" : "");
                self::printClause($pdf, 'PRIMERO: INDIVIDUALIZACION, NATURALEZA DE LOS SERVICIOS Y CARGO', "Complementando la comparecencia conforme al Art. 10 N° 2 del Código del Trabajo, el Trabajador ({$indivDetalle}) se compromete a prestar servicios personales y subordinados para el Empleador desempeñando el cargo de {$cargo}. Funciones principales: {$funciones}");
                self::printClause($pdf, 'SEGUNDO: LUGAR DE PRESTACION DE SERVICIOS (ART. 12 COD. DEL TRABAJO)', "El Trabajador prestara sus servicios en las dependencias ubicadas en {$lugar}. De conformidad con el articulo 12 del Codigo del Trabajo, el Empleador podra alterar la naturaleza de los servicios o el recinto laboral siempre que se trate de labores similares y dentro de la misma localidad sin menoscabo para el Trabajador.");

                if ($modJornada === 'art22') {
                    // Opción B: Exento de Jornada Art. 22 Inciso 2° CdT (reforma Ley 21.561)
                    self::printClause($pdf, 'TERCERO: EXCLUSION DE JORNADA (ARTICULO 22 INCISO 2° CODIGO DEL TRABAJO — LEY 21.561)', "El Trabajador queda excluido de la limitacion de jornada ordinaria conforme al articulo 22 inciso segundo del Codigo del Trabajo (modificado por Ley N° 21.561), por desempenarse como gerente, administrador, apoderado con facultades de administracion o por trabajar sin fiscalizacion superior inmediata en razon de la naturaleza de sus labores.");
                } else if ($modJornada === 'teletrabajo') {
                    // Opción C: Teletrabajo / Híbrido Ley N° 21.220 con Derecho a Desconexión (13 Cláusulas)
                    $teleDist = $formData['f_trab_teletrabajo_dist'] ?? 'Modalidad hibrida: 3 dias remotos y 2 dias presenciales';
                    $teleCosto = $formData['f_trab_teletrabajo_costo'] ?? '$35.000 CLP mensuales por concepto de asignacion de teletrabajo';
                    $teleDescon = $formData['f_trab_teletrabajo_desconexion'] ?? 'Desconexion total garantizada de al menos 12 horas continuas entre jornadas';

                    self::printClause($pdf, 'TERCERO: JORNADA Y TRABAJO A DISTANCIA (LEY N° 21.220 Y ART. 152 QUATER)', "Las partes acuerdan que las labores se ejecutaran bajo modalidad de trabajo a distancia o teletrabajo regulada por el Capitulo IX del Titulo II del Libro I del Codigo del Trabajo, con distribucion: {$teleDist}. La jornada semanal se regira por {$jornada} con control de conexion digital y colacion diaria de {$colacionTiempo}.");
                } else if ($modJornada === 'a_trato') {
                    // Opción D: Contrato a Trato (Modelo Oficial DT)
                    $tratoPiezas = $formData['f_trab_trato_piezas'] ?? 'Confección y ejecución de piezas o unidades operativas asignadas.';
                    $tratoMinimo = $formData['f_trab_trato_minimo'] ?? '50 unidades semanales';
                    self::printClause($pdf, 'TERCERO: MODALIDAD A TRATO, PIEZAS Y JORNADA DE TRABAJO (MODELO DT)', "El Trabajador deberá confeccionar o ejecutar las siguientes piezas o unidades: {$tratoPiezas} El Trabajador tendrá como obligación rendir semanalmente un mínimo de {$tratoMinimo}. La jornada de trabajo será de {$jornada}, con descanso de colación de {$colacionTiempo} no imputable a la jornada y registro mediante {$asistenciaSist}.");
                } else {
                    // Opción A: Jornada Ordinaria Ley 40 Horas (12 Cláusulas - Recomendado)
                    self::printClause($pdf, 'TERCERO: JORNADA DE TRABAJO (LEY N° 21.561 DE 40 HORAS)', "La jornada ordinaria semanal será de {$jornada}. El Trabajador dispondrá de un tiempo diario para colación de {$colacionTiempo}, no imputable a la jornada. El control de asistencia y cómputo de horas se efectuará mediante {$asistenciaSist}.");
                }

                if ($modJornada === 'a_trato') {
                    $tratoValorNum = (int)($formData['f_trab_trato_valor'] ?? 8500);
                    $tratoValor = '$' . number_format($tratoValorNum, 0, ',', '.') . ' CLP (' . self::montoEnPalabras($tratoValorNum) . ')';
                    $tratoPeriodo = $formData['f_trab_trato_periodo'] ?? 'Mensual';
                    $remuTxt = "a) Remuneración a Trato: Por cada pieza fabricada o trabajo específico ejecutado recibirá la cantidad de {$tratoValor}, pagada con periodicidad {$tratoPeriodo}, garantizando en todo caso el ingreso mínimo mensual proporcional y semana corrida (Art. 45 CdT); ";
                } else {
                    $remuTxt = "a) Sueldo Base mensual de {$sueldo}, liquidado y pagado por períodos vencidos y en forma proporcional a los días trabajados; ";
                }
                $remuTxt .= "b) Gratificación Legal según modalidad de {$grat}; c) Asignación no remuneracional de colación de {$colacion}; d) Asignación no remuneracional de movilización de {$movil}";
                if ($otrosBenef !== '') {
                    $remuTxt .= "; e) Otros beneficios pactados: {$otrosBenef}";
                }
                $remuTxt .= ". Pago el {$diaPago} mediante transferencia a: {$bancoDatos}.";
                self::printClause($pdf, 'CUARTO: REMUNERACION Y BENEFICIOS', "El Empleador pagará al Trabajador: {$remuTxt}");

                self::printClause($pdf, 'QUINTO: DESCUENTOS LEGALES Y SEGURIDAD SOCIAL', "De las remuneraciones se deducirán los impuestos aplicables, las cotizaciones previsionales ({$afp}), salud ({$salud}), Seguro de Cesantía (Ley N° 19.728) y demás autorizados por el artículo 58 del Código del Trabajo.");

                if ($duracion === 'Plazo Fijo') {
                    $topeTxt = ($plazoCausal === '2_ANOS') ? '2 años por tratarse de gerente o profesional/técnico superior' : '1 año';
                    $terminoLabel = $fechaTermino ?: '[Fecha de Término]';
                    self::printClause($pdf, 'SEXTO: DURACION A PLAZO FIJO Y FECHA DE INGRESO (ART. 159 N° 4 CDT)', "El presente contrato durará hasta el {$terminoLabel}, rigiéndose por el artículo 159 N° 4 del Código del Trabajo: tope legal de {$topeTxt}; solo admite una renovación (la segunda renovación o continuación de servicios tras expirar el plazo lo transforma en indefinido); en contratos de 30 días o menos se entiende incluido el feriado proporcional. Se deja constancia que el Trabajador ingresó al servicio del Empleador el {$fechaInicio}.");
                } else {
                    self::printClause($pdf, 'SEXTO: DURACION DEL CONTRATO Y FECHA DE INGRESO', "El presente contrato tendrá una duración de modalidad {$duracion}. Se deja expresa constancia que el Trabajador ingresó a prestar servicios al Empleador el {$fechaInicio}.");
                }

                $riohsTxt = ($riohsMode === 'ENTREGA')
                    ? "y acatar en todas sus partes el Reglamento Interno de Orden, Higiene y Seguridad (RIOHS) de la empresa, cuyas normas declara conocer y cuyo ejemplar recibe en este acto, "
                    : "";
                self::printClause($pdf, 'SEPTIMO: OBLIGACIONES, PROHIBICIONES Y REGLAMENTO INTERNO', "El Trabajador se compromete a desempeñar sus labores con probidad, lealtad y cuidado, acatando las órdenes de su jefe inmediato o gerencia, {$riohsTxt}y las normas de prevención de riesgos y EPP.");

                if ($modJornada === 'a_trato') {
                    $tratoReemplazo = $formData['f_trab_trato_reemplazo'] ?? 'SI';
                    $tratoProhib = $formData['f_trab_trato_prohibicion'] ?? 'SI';
                    $pactosTxt = '';
                    if ($tratoReemplazo === 'SI') {
                        $pactosTxt .= "1) Pacto de Reemplazo Compatible: El Trabajador se compromete a reemplazar a otro trabajador cuando por enfermedad u otras razones no concurra a sus labores en trabajo compatible, manteniendo su trato sin percibir menos remuneración. ";
                    }
                    if ($tratoProhib === 'SI') {
                        $pactosTxt .= "2) Prohibición en el Giro (Art. 160 N° 2 CdT): Se prohíbe ejecutar negociaciones dentro del giro del negocio del Empleador o divulgar antecedentes técnicos o materiales a la competencia, siendo causal de término inmediato.";
                    }
                    if ($pactosTxt !== '') {
                        self::printClause($pdf, 'PACTOS ESPECIALES DEL CONTRATO A TRATO (ART. 10 N° 7 CDT)', trim($pactosTxt));
                    }
                }

                self::printClause($pdf, 'OCTAVO: CONFIDENCIALIDAD Y PROPIEDAD INTELECTUAL', "El Trabajador mantendrá estricta reserva de toda información técnica, comercial o confidencial. Toda obra intelectual, invención o programa computacional desarrollado corresponderá exclusivamente al Empleador (Leyes 17.336 y 19.039).");
                self::printClause($pdf, 'NOVENO: PREVENCION, ACOSO Y VIOLENCIA EN EL TRABAJO (LEY KARIN N° 21.643)', "Las partes adhieren a una política de tolerancia cero frente al acoso laboral, acoso sexual y violencia en el trabajo, obligándose al estricto cumplimiento del protocolo de prevención, investigación y sanción establecido en la Ley N° 21.643 (Ley Karin).");
                self::printClause($pdf, 'DECIMO: TERMINACION DEL CONTRATO', "El contrato terminará por las causales legales estipuladas en los artículos 159, 160 y 161 del Código del Trabajo, cumpliendo con las formalidades del artículo 162.");
                self::printClause($pdf, 'DECIMO PRIMERO: DOMICILIO Y JURISDICCION', "Para todos los efectos legales, las partes fijan su domicilio en la ciudad del lugar de prestación de servicios y se someten a la competencia de los Juzgados de Letras del Trabajo correspondientes.");
                self::printClause($pdf, 'DECIMO SEGUNDO: REGISTRO ELECTRONICO LABORAL (REL) Y ENTREGA DE EJEMPLARES', "El Empleador registrará el presente contrato en el portal electrónico Mi DT de la Dirección del Trabajo (Art. 9 Cód. del Trabajo y Ley 21.327). El documento se firma en dos ejemplares mediante firma electrónica (Ley N° 19.799), declarando el Trabajador haber recibido en este acto su ejemplar íntegro como fiel reflejo de la relación laboral.");

                if ($modJornada === 'teletrabajo') {
                    self::printClause($pdf, 'DECIMO TERCERO: DERECHO A DESCONEXION DIGITAL Y COSTOS OPERACIONALES (LEY 21.220)', "1. Conforme al Art. 152 quater J del Codigo del Trabajo, el Trabajador gozara de: {$teleDescon}. 2. El Empleador proporcionara herramientas operativas y pagara asignacion mensual compensatoria de {$teleCosto} por internet y electricidad.");
                }
                break;

            case 'reconocimiento-deuda-pagare-privado':
                $modDeuda = $formData['f_deuda_modalidad'] ?? 'opcion_a';
                $deuda = !empty($formData['deuda_total']) ? '$' . number_format($formData['deuda_total'], 0, ',', '.') . ' CLP' : '$3.500.000 CLP';
                $cuotas = $formData['cuotas'] ?? ($formData['f_deuda_cuotas'] ?? '10');
                $causa = $formData['causa'] ?? ($formData['f_deuda_causa'] ?? 'Saldo insoluto por operaciones y suministros comerciales');
                $diaPago = $formData['dia_pago'] ?? ($formData['f_deuda_dia_pago'] ?? '10');
                $interes = $formData['interes'] ?? ($formData['f_deuda_interes'] ?? 'Interes Maximo Convencional fijado por la CMF');
                $pagare = $formData['pagare'] ?? ($formData['f_deuda_pagare'] ?? 'Con suscripcion paralela de Pagare');

                self::printClause($pdf, 'PRIMERO: RECONOCIMIENTO EXPRESO Y LIQUIDO DE LA DEUDA', "El Deudor reconoce expresa, pura, simple e irrevocablemente adeudar al Acreedor la suma liquida de {$deuda}.");
                self::printClause($pdf, 'SEGUNDO: CAUSA U ORIGEN LICITO DE LA OBLIGACION', "La deuda proviene de: {$causa}, declarando el Deudor haber recibido a su total conformidad las contraprestaciones y bienes respectivos.");
                self::printClause($pdf, 'TERCERO: CALENDARIO DE PAGO EN CUOTAS MENSUALES', "La obligacion se solucionara en {$cuotas} cuotas mensuales, iguales y sucesivas, pagaderas a mas tardar el dia {$diaPago} de cada mes calendario mediante transferencia bancaria o vale vista.");

                if ($modDeuda === 'opcion_b') {
                    // Opción B: Con Codeudor Solidario / Fiador y Aval (8 Cláusulas)
                    $avalNom = $formData['aval_nombre'] ?? ($formData['f_deuda_aval_nombre'] ?? 'Fiador y Codeudor');
                    $avalRut = $formData['aval_rut'] ?? ($formData['f_deuda_aval_rut'] ?? '11.222.333-4');

                    self::printClause($pdf, 'CUARTO: INTERES PENAL MORATORIO (LEY N° 18.010)', "En caso de simple retardo o mora en cualquiera de las cuotas, se devengara de pleno derecho: {$interes} hasta su extincion total.");
                    self::printClause($pdf, 'QUINTO: CLAUSULA DE ACELERACION IPSO FACTO', "El no pago oportuno de cualquiera de las cuotas facultara al Acreedor a hacer exigible de inmediato el total del saldo insoluto como de plazo vencido.");
                    self::printClause($pdf, 'SEXTO: OBLIGACION SOLIDARIA DE FIADOR Y AVAL', "Comparece Don/Dona {$avalNom}, RUT N° {$avalRut}, constituyendose en fiador, aval y codeudor solidario de todas las obligaciones, cuotas, intereses y costas asumidas en este instrumento, renunciando formalmente a los beneficios de orden y excusion.");
                    self::printClause($pdf, 'SEPTIMO: PAGARE EN GARANTIA Y MERITO EJECUTIVO', "En resguardo del credito se estipula: {$pagare}, sin que ello importe novacion.");
                    self::printClause($pdf, 'OCTAVO: DOMICILIO Y JURISDICCION', "Para todos los efectos legales, las partes y el codeudor solidario fijan domicilio en la ciudad de Santiago y prorrogan competencia ante sus Tribunales Ordinarios.");
                } else if ($modDeuda === 'opcion_c') {
                    // Opción C: Transaccional Judicial / Pre-Demanda con Confesión de Deuda Art. 434 CPC (7 Cláusulas)
                    $pactoProc = $formData['pacto_cpc'] ?? ($formData['f_deuda_cpc_tribunal'] ?? 'Sometimiento a gestion preparatoria Art. 434 N° 5 CPC');

                    self::printClause($pdf, 'CUARTO: VALOR DE COSA JUZGADA Y PREVENCION DE LITIGIO (ART. 2446 CC)', "Las partes celebran este acto con el caracter de transaccion extrajudicial para precaver un litigio inminente, con efecto de cosa juzgada en ultima instancia (Art. 2460 Codigo Civil).");
                    self::printClause($pdf, 'QUINTO: PACTO PROCESAL PREPARATORIO DE VIA EJECUTIVA (ART. 434 N° 5 CPC)', "Para efectos de cobro compulsivo, las partes pactan expresamente: {$pactoProc}, habilitando embargo y ejecucion inmediata de bienes.");
                    self::printClause($pdf, 'SEXTO: NOTIFICACION ELECTRONICA Y DOMICILIO PROCESAL', "El Deudor designa domicilio procesal el indicado en la comparecencia y autoriza notificacion por correo electronico conforme a la Ley N° 20.886 de Tramitacion Electronica.");
                    self::printClause($pdf, 'SEPTIMO: COSTAS Y GASTOS DE COBRANZA', "Todas las costas judiciales originadas por el cobro compulsivo seran de exclusivo cargo del Deudor moroso.");
                } else {
                    // Opción A: Notarial Bancario con Cláusula de Aceleración y Pagaré (6 Cláusulas - Recomendado)
                    self::printClause($pdf, 'CUARTO: INTERESES PENALES MORATORIOS (LEY N° 18.010)', "La mora devengara diariamente de pleno derecho: {$interes} sobre el capital insoluto.");
                    self::printClause($pdf, 'QUINTO: CLAUSULA DE ACELERACION Y RENUNCIA A REQUERIMIENTO', "El no pago de cualquiera de las cuotas hara exigible de inmediato la totalidad del saldo insoluto, renunciando el Deudor a requerimiento judicial previo de pago.");
                    self::printClause($pdf, 'SEXTO: PAGARE EN GARANTIA Y DOMICILIO ESPECIAL', "Regimen de titulos: {$pagare}. Las partes fijan domicilio unico en Santiago y prorrogan competencia ante sus Tribunales Ordinarios en lo Civil.");
                }
                break;

            case 'salvoconducto-mudanza':
                $modMud = $formData['f_mud_modalidad'] ?? 'opcion_a';
                $origen = $formData['f_mud_origen'] ?? 'Av. Grecia 1234, Depto 301, Nunoa, Santiago';
                $destino = $formData['f_mud_destino'] ?? 'Av. El Bosque 567, Renaca, Vina del Mar';
                $fechaMud = $formData['f_mud_fecha'] ?? 'Fecha programada';
                $calidad = $formData['f_mud_calidad_inmueble'] ?? 'Propietario legitimo del inmueble de origen';
                $vehiculo = $formData['f_mud_vehiculo'] ?? 'Camion de carga';
                $chofer = $formData['f_mud_conductor'] ?? 'Empresa de flete / Conductor autorizado';
                $impedimentos = $formData['f_mud_impedimentos'] ?? 'Sin orden judicial, embargo ni deuda de arriendo pendiente';

                if ($modMud === 'opcion_b') {
                    // Opción B: Interregional de Larga Distancia con Declaración de Carga (6 Cláusulas)
                    $bultos = $formData['f_mud_bultos'] ?? 'Muebles de hogar y electrodomesticos';
                    $ruta = $formData['f_mud_ruta'] ?? 'Ruta carretera interregional';
                    $sag = $formData['f_mud_sag'] ?? 'Carga libre de productos agropecuarios restringidos por el SAG';

                    self::printClause($pdf, 'PRIMERO: COMPARECENCIA Y CALIDAD JURIDICA DEL DECLARANTE', "El Declarante expone bajo juramento ser {$calidad} respecto del inmueble de origen, teniendo la libre y exclusiva disposicion de los bienes corporales muebles que se trasladan.");
                    self::printClause($pdf, 'SEGUNDO: ITINERARIO INTERREGIONAL Y FECHA DE TRASLADO', "El traslado se efectuara desde {$origen} con destino definitivo a {$destino}, programado para {$fechaMud}, a traves de la ruta: {$ruta}.");
                    self::printClause($pdf, 'TERCERO: IDENTIFICACION DEL VEHICULO DE TRANSPORTE Y CHOFER', "El porteo sera ejecutado mediante el vehiculo: {$vehiculo}, a cargo del transportista/conductor: {$chofer}.");
                    self::printClause($pdf, 'CUARTO: DESGLOSE DETALLADO DE BULTOS Y EFECTOS DECLARADOS', "La carga transportada comprende estrictamente los siguientes enseres y bienes domesticos de propiedad del declarante: {$bultos}.");
                    self::printClause($pdf, 'QUINTO: CUMPLIMIENTO SANITARIO, ADUANAS Y BARRERAS DEL SAG', "De conformidad a las regulaciones sanitarias y de control fitozoosanitario interregional: {$sag}.");
                    self::printClause($pdf, 'SEXTO: INEXISTENCIA DE IMPEDIMENTOS Y SALVOCONDUCTO (LEY N° 20.227)', "El declarante reitera bajo juramento que: {$impedimentos}, extendiendose el presente instrumento con pleno valor de salvoconducto oficial ante Carabineros de Chile y autoridades fiscalizadoras.");
                } else if ($modMud === 'opcion_c') {
                    // Opción C: Mudanza Corporativa / Traslado de Oficinas y Bienes de Capital (5 Cláusulas)
                    $datosEmp = $formData['f_mud_empresa_datos'] ?? 'Razon social y sucursales de la empresa';
                    $equipTi = $formData['f_mud_ti_equipos'] ?? 'Equipamiento informatico e infraestructura TI';
                    $archCont = $formData['f_mud_archivos'] ?? 'Archivos de oficina y documentacion contable';

                    self::printClause($pdf, 'PRIMERO: PERSONERIA Y TITULARIDAD DE ACTIVOS CORPORATIVOS', "El compareciente actua en representacion de la persona juridica: {$datosEmp}, declarando que la empresa es duena legitima de todos los activos, equipos y mobiliario que se trasladan.");
                    self::printClause($pdf, 'SEGUNDO: SUCURSALES DE ORIGEN, DESTINO Y CALENDARIO', "El traslado corporativo se efectua desde las oficinas ubicadas en {$origen} hacia las dependencias de {$destino}, durante la jornada de: {$fechaMud}.");
                    self::printClause($pdf, 'TERCERO: INVENTARIO DE INFRAESTRUCTURA TI Y MOBILIARIO', "La carga esta constituida por: a) Equipamiento TI y Servidores: {$equipTi}; b) Archivos y Libros Contables: {$archCont}.");
                    self::printClause($pdf, 'CUARTO: LOGISTICA DE TRANSPORTE Y GUIAS DE TRASLADO', "El transporte es ejecutado por el vehiculo {$vehiculo}, conducido por {$chofer}, acompanandose Guia de Despacho de Traslado Interno sin venta conforme a normas del SII.");
                    self::printClause($pdf, 'QUINTO: INEXISTENCIA DE EMBARGOS Y VALOR ANTE CARABINEROS (LEY 20.227)', "La empresa declara bajo juramento que: {$impedimentos}, sirviendo el presente de salvoconducto corporativo valido ante Carabineros de Chile e inspectores del MTT.");
                } else {
                    // Opción A: Formato Ley 20.227 con Acreditación de Dominio / No Impedimento (5 Cláusulas - Recomendado)
                    self::printClause($pdf, 'PRIMERO: DECLARACION BAJO JURAMENTO Y CALIDAD JURIDICA', "El Declarante expone bajo fe de juramento ser: {$calidad} respecto del inmueble desde donde se efectua la mudanza, contando con plena facultad de disposicion de los bienes muebles que se trasladan.");
                    self::printClause($pdf, 'SEGUNDO: DOMICILIOS DE ORIGEN Y DESTINO', "El traslado material de muebles y enseres de hogar se efectua desde: {$origen}, teniendo como destino y nueva morada: {$destino}.");
                    self::printClause($pdf, 'TERCERO: FECHA Y CONDICIONES DE LA MUDANZA', "La operacion de mudanza se desarrollara el dia: {$fechaMud}.");
                    self::printClause($pdf, 'CUARTO: MEDIO DE TRANSPORTE Y OPERADOR DEL FLETE', "El transporte sera ejecutado por el vehiculo de carga: {$vehiculo}, a cargo de: {$chofer}.");
                    self::printClause($pdf, 'QUINTO: INEXISTENCIA DE IMPEDIMENTOS LEGALES Y SALVOCONDUCTO (LEY N° 20.227)', "En cumplimiento de los articulos 1°, 2°, 3° y 4° de la Ley N° 20.227, el declarante acredita solemnemente: {$impedimentos}. Si el declarante ocupa el inmueble en calidad de arrendatario, deja constancia de contar con autorizacion del propietario, contrato de arrendamiento y recibos de renta y servicios basicos al dia para exhibir ante Carabineros de Chile.");
                }
                break;

            case 'autorizacion-domicilio-tributario-sii':
                $modSii = $formData['f_sii_modalidad'] ?? 'opcion_a';
                $siiDir = $formData['f_sii_direccion'] ?? 'Av. Andres Bello 2711, Piso 8, Oficina 802, Las Condes, Santiago';
                $siiRol = $formData['f_sii_rol'] ?? '1234-56 de Las Condes';
                $siiDest = $formData['f_sii_destino'] ?? 'Domicilio tributario, comercial, postal y administrativo exclusivo';
                $siiVig = $formData['f_sii_vigencia'] ?? 'Indefinida mientras subsista el giro de la sociedad';
                $siiRest = $formData['f_sii_restitucion'] ?? 'Aviso escrito previo de 60 dias corridos para que la empresa traslade su domicilio tributario en el SII';

                if ($modSii === 'opcion_c') {
                    // Opción C: Declaración Jurada Simple Unipersonal del Propietario (4 Cláusulas)
                    $apercib = $formData['f_sii_apercibimiento'] ?? 'Bajo fe de juramento y apercibimiento del Art. 210 del Codigo Penal en caso de falsedad en declaracion jurada ante la autoridad tributaria';
                    $empNom = $formData['parte_b_nombre'] ?? ($formData['f_parte_b_nombre'] ?? 'Sociedad Beneficiaria');
                    $empRut = $formData['parte_b_rut'] ?? ($formData['f_parte_b_rut'] ?? '77.888.999-0');

                    self::printClause($pdf, 'DECLARACION PRIMERA: CALIDAD DE PROPIETARIO Y ROL DE AVALUO FISCAL', "El declarante expone bajo juramento ser el legitimo y exclusivo propietario del inmueble ubicado en {$siiDir}, enrolado ante el Servicio de Impuestos Internos bajo el Rol N° {$siiRol}.");
                    self::printClause($pdf, 'DECLARACION SEGUNDA: AUTORIZACION EXPRESA DE USO Y DESTINO TRIBUTARIO', "Autoriza en forma libre y expresa a {$empNom} (RUT N° {$empRut}) para fijar y acreditar su domicilio tributario, comercial y administrativo en dicho inmueble para inicio de actividades, verificacion de actividad y timbraje ante el SII.");
                    self::printClause($pdf, 'DECLARACION TERCERA: DESTINO EXCLUSIVO Y VIGENCIA', "La autorizacion se concede para: {$siiDest}, con vigencia de: {$siiVig}, declarando que el inmueble se encuentra libre de gravamenes que impidan este acto.");
                    self::printClause($pdf, 'DECLARACION CUARTA: APERCIBIMIENTO LEGAL Y RESPONSABILIDAD PENAL (ART. 210 CP)', "El declarante asume plena responsabilidad legal sobre la veracidad de lo manifestado, conociendo las sanciones penales por perjurio del Art. 210 del Codigo Penal: {$apercib}.");
                } else if ($modSii === 'opcion_b') {
                    // Opción B: Autorización por Subarrendamiento / Espacio Co-Work (6 Cláusulas)
                    $facCowork = $formData['f_sii_facultad_cowork'] ?? 'Facultad expresa segun contrato de arrendamiento matriz y estatutos del centro de negocios';
                    $servVirt = $formData['f_sii_servicios_virtual'] ?? 'Recepcion de correspondencia postal, notificacion del SII y uso de salas de reuniones';

                    self::printClause($pdf, 'PRIMERO: INMUEBLE, INSTALACIONES Y ROL DE AVALUO FISCAL', "El Operador Co-Work es poseedor y administrador del inmueble ubicado en {$siiDir}, Rol de Avaluo SII N° {$siiRol}.");
                    self::printClause($pdf, 'SEGUNDO: FACULTADES EXPRESAS DE CESION Y SUBARRENDAMIENTO', "El Operador declara y acredita facultades suficientes para ceder domicilio tributario a terceros: {$facCowork}, conforme a la Circular N° 31 de 2007 del SII.");
                    self::printClause($pdf, 'TERCERO: SERVICIOS DE OFICINA VIRTUAL Y RECEPCION TRIBUTARIA', "Se autoriza formalmente a la empresa a fijar su domicilio tributario y comercial en el inmueble, incluyendo los servicios de: {$servVirt}.");
                    self::printClause($pdf, 'CUARTO: DESTINO EXCLUSIVO Y VERIFICACION DE ACTIVIDAD DEL SII', "Destino autorizado: {$siiDest}. La empresa se compromete a mantener en el recinto su documentacion legal y colaborar en visitas inspectivas de funcionarios del SII.");
                    self::printClause($pdf, 'QUINTO: VIGENCIA Y PROCEDIMIENTO DE TRASLADO DE DOMICILIO', "Vigencia de {$siiVig}. Al termino del contrato rige el siguiente procedimiento: {$siiRest}.");
                    self::printClause($pdf, 'SEXTO: DOMICILIO CONVENCIONAL Y JURISDICCION', "Las partes fijan domicilio convencional en la ciudad de Santiago y se someten a la jurisdiccion de sus Tribunales Ordinarios de Justicia.");
                } else {
                    // Opción A: Comodato Gratuito Inmobiliario - Formato Estándar SII Art. 2174 CC (5 Cláusulas - Recomendado)
                    self::printClause($pdf, 'PRIMERO: INDIVIDUALIZACION DEL INMUEBLE Y ROL DE AVALUO FISCAL', "El Comodante declara ser el exclusivo dueno del inmueble ubicado en {$siiDir}, Rol de Avaluo Fiscal SII N° {$siiRol}.");
                    self::printClause($pdf, 'SEGUNDO: OTORGAMIENTO DE COMODATO GRATUITO (ART. 2174 CODIGO CIVIL)', "El Comodante entrega en comodato o prestamo de uso a titulo enteramente gratuito a la Comodataria el uso del inmueble para fijar, acreditar y mantener su domicilio tributario, comercial y postal oficial ante el Servicio de Impuestos Internos (SII), Circular N° 31 de 2007.");
                    self::printClause($pdf, 'TERCERO: DESTINO EXCLUSIVO Y PROHIBICION DE CESION', "El inmueble se destinara exclusivamente a: {$siiDest}. Se prohibe ceder o subarrendar el uso del domicilio tributario a terceros sin consentimiento escrito.");
                    self::printClause($pdf, 'CUARTO: VIGENCIA Y PROCEDIMIENTO DE RESTITUCION / REVOCACION', "El comodato rige por: {$siiVig}. Procedimiento de restitucion: {$siiRest}, debiendo la empresa tramitar y acreditar el cambio de domicilio en el SII.");
                    self::printClause($pdf, 'QUINTO: INDEMNIDAD PATRIMONIAL Y DOMICILIO CONVENCIONAL', "El Comodante/Propietario no asume responsabilidad solidaria ni subsidiaria por las obligaciones tributarias, laborales o comerciales de la sociedad beneficiaria. Las partes fijan domicilio en Santiago y prorrogan competencia ante sus Tribunales Ordinarios en lo Civil.");
                }
                break;

            case 'poder-especial-privado':
                $modPoder = $formData['f_poder_modalidad'] ?? 'opcion_a';
                $fac = $formData['f_poder_facultades'] ?? 'Representar al mandante en gestiones administrativas';
                $vig = $formData['f_poder_vigencia'] ?? '6 meses contados desde la firma digital';
                $del = $formData['f_poder_delegar'] ?? 'Sin facultad de delegacion ni sustitucion en terceros';
                $cuentas = $formData['f_poder_cuentas'] ?? 'Rendicion de cuentas con culpa leve conforme al Art. 2129 del Codigo Civil';

                if ($modPoder === 'opcion_b') {
                    // Opción B: Poder para Representación en Asambleas de Copropietarios (Ley 21.442 - 4 Cláusulas)
                    $edif = $formData['f_poder_edificio'] ?? 'Comunidad Edificio Nueva Providencia';
                    $unidad = $formData['f_poder_unidad'] ?? 'Departamento 402 y bodega';
                    $asamTipo = $formData['f_poder_asamblea_tipo'] ?? 'Voz y voto pleno para asambleas de copropietarios ordinarias y extraordinarias';

                    self::printClause($pdf, 'PRIMERO: DOMINIO DE LA UNIDAD INMOBILIARIA', "El Mandante declara ser legitimo y exclusivo propietario de: {$unidad}, ubicada en el edificio o condominio: {$edif}, sujeto a la Ley N° 21.442 sobre Copropiedad Inmobiliaria.");
                    self::printClause($pdf, 'SEGUNDO: FACULTADES DE VOZ Y VOTO EN ASAMBLEAS (LEY N° 21.442)', "El Mandante confiere poder especial suficiente al Mandatario (quien no podra ser el administrador del condominio) para asistir con derecho a voz y voto a las Asambleas de Copropietarios: {$asamTipo}, y suscribir actas, acreditando la calidad de copropietario habil al dia en gastos comunes cuando proceda.");
                    self::printClause($pdf, 'TERCERO: VIGENCIA Y REVOCABILIDAD', "El poder rige por: {$vig}. Puede ser revocado en cualquier momento comunicandolo por escrito a la Administracion. Regimen de delegacion: {$del}.");
                    self::printClause($pdf, 'CUARTO: RESPONSABILIDAD Y RENDICION DE CUENTAS', "Rendicion de cuentas y deber de lealtad: {$cuentas}. Las partes fijan domicilio convencional en Santiago.");
                } else if ($modPoder === 'opcion_c') {
                    // Opción C: Poder para Trámites de Vehículos Motorizados (Registro Civil / PRT - 5 Cláusulas)
                    $pat = $formData['f_poder_auto_patente'] ?? 'BB-CC-34';
                    $auto = $formData['f_poder_auto_datos'] ?? 'Vehiculo motorizado';
                    $tramites = $formData['f_poder_auto_tramites'] ?? 'Tramites de padron, duplicado de placas y revision tecnica en PRT';

                    self::printClause($pdf, 'PRIMERO: INDIVIDUALIZACION DEL VEHICULO MOTORIZADO', "El Mandante es dueno del vehiculo: {$auto}, Placa Patente Unica (PPU) {$pat}, inscrito a su nombre en el Registro de Vehiculos Motorizados del Registro Civil.");
                    self::printClause($pdf, 'SEGUNDO: FACULTADES ESPECIALES ANTE EL REGISTRO CIVIL Y PRT', "Confiere poder al Mandatario para gestionar: {$tramites}, suscribir solicitudes oficiales y retirar certificados y distintivos.");
                    self::printClause($pdf, 'TERCERO: GESTIONES MUNICIPALES Y TRANSITO', "El Mandatario podra tramitar y pagar el Permiso de Circulacion en Direcciones de Transito y contratar el SOAP respectivo.");
                    self::printClause($pdf, 'CUARTO: VIGENCIA Y PROHIBICION DE DISPOSICION PATRIMONIAL', "Vigencia: {$vig}, actuando {$del}. Se deja expresa constancia de que este mandato NO faculta para vender, transferir, prendar ni gravar el vehiculo.");
                    self::printClause($pdf, 'QUINTO: RESPONSABILIDAD, RENDICION DE CUENTAS Y JURISDICCION', "El Mandatario respondera de sus actos con arreglo al mandato civil: {$cuentas}, fijando las partes domicilio en Santiago.");
                } else {
                    // Opción A: Mandato Administrativo / Trámites y Encomiendas (5 Cláusulas - Recomendado)
                    self::printClause($pdf, 'PRIMERO: OBJETO DEL MANDATO Y ENCARGO', "El Mandante confiere poder especial al Mandatario, quien acepta para si, para que en su nombre y representacion realice todas las actuaciones necesarias para el encargo conferido.");
                    self::printClause($pdf, 'SEGUNDO: FACULTADES ESPECIFICAS DELEGADAS', "Facultades especificas conferidas: {$fac}.");
                    self::printClause($pdf, 'TERCERO: VIGENCIA DEL PODER ESPECIAL', "El presente mandato tendra una duracion de: {$vig}, vencida la cual cesaran de pleno derecho las facultades sin necesidad de notificacion judicial.");
                    self::printClause($pdf, 'CUARTO: REGIMEN DE DELEGACION Y SUSTITUCION', "Regimen de sustitucion: {$del}. Toda actuacion ejecutada por terceros carecera de validez frente al Mandante.");
                    self::printClause($pdf, 'QUINTO: RENDICION DE CUENTAS, EXCLUSION JUDICIAL Y TRIBUNALES', "Conforme a los Arts. 2129 y 2155 del Codigo Civil: {$cuentas}. Este mandato NO faculta para comparecer en juicio ni realizar gestiones judiciales (Ley N° 18.120). Las partes fijan domicilio convencional en la comuna y ciudad de Santiago.");
                }
                break;

            case 'declaracion-jurada-residencia':
                $modRes = $formData['f_res_modalidad'] ?? 'opcion_a';
                $declDom = $formData['f_decl_domicilio'] ?? ($formData['parte_a_domicilio'] ?? 'Pasaje Los Copihues 456, Maipu, Santiago');
                $declFin = $formData['f_decl_destino'] ?? 'tramites bancarios y escolares';
                $antiguedad = $formData['f_res_antiguedad'] ?? 'Mas de 3 anos continuos';

                if ($modRes === 'opcion_b') {
                    // Opción B: Familiar / Acreditación de Carga para Becas y Asignaciones (5 Cláusulas)
                    $cargas = $formData['f_res_cargas'] ?? 'Conyuge e hijos menores en Registro Social de Hogares';
                    $prog = $formData['f_res_programa'] ?? 'Beneficios estudiantiles FUAS, Gratuidad y subsidios estatales';

                    self::printClause($pdf, 'PRIMERO: DECLARACION SOLEMNE DE DOMICILIO FAMILIAR', "El declarante acredita bajo juramento que su morada habitual y residencia principal familiar corresponde al inmueble ubicado en: {$declDom}.");
                    self::printClause($pdf, 'SEGUNDO: TIEMPO DE RESIDENCIA CONTINUA', "Que habita dicho hogar en forma ininterrumpida por un lapso no inferior a: {$antiguedad}.");
                    self::printClause($pdf, 'TERCERO: COHABITACION Y CARGAS FAMILIARES', "Se deja constancia de que en dicho hogar cohabitan bajo su sustento economico las siguientes cargas: {$cargas}.");
                    self::printClause($pdf, 'CUARTO: DESTINO EXCLUSIVO PARA POSTULACION ESTATAL', "La presente declaracion se emite a efectos exclusivos de: {$prog}.");
                    self::printClause($pdf, 'QUINTO: RESPONSABILIDAD PENAL POR PERJURIO (ART. 210 CP)', "El declarante asume plena responsabilidad legal sobre lo expresado, conociendo las sanciones penales contempladas en el Art. 210 del Codigo Penal ante declaraciones falsas.");
                } else if ($modRes === 'opcion_c') {
                    // Opción C: Independiente con Respaldo de Movimientos y Arriendo (5 Cláusulas)
                    $serv = $formData['f_res_servicios'] ?? 'Arrendatario con cuentas de servicios a su nombre';
                    $banco = $formData['f_res_banco'] ?? 'Acreditacion ante instituciones financieras y bancarias';

                    self::printClause($pdf, 'PRIMERO: ACREDITACION DE DOMICILIO Y ASIENTO HABITUAL', "Que el declarante tiene su asiento legal y domicilio efectivo en la propiedad de: {$declDom}, con residencia de {$antiguedad}.");
                    self::printClause($pdf, 'SEGUNDO: CALIDAD DE OCUPACION Y SUMINISTROS', "Detenta la ocupacion del inmueble como: {$serv}, encontrandose los suministros domiciliarios al dia.");
                    self::printClause($pdf, 'TERCERO: DESTINO COMERCIAL Y FINANCIERO', "La presente declaracion jurada se extiende para: {$banco}.");
                    self::printClause($pdf, 'CUARTO: VALIDEZ DE NOTIFICACIONES', "Designa dicho domicilio como valido para la recepcion de correspondencia bancaria y notificaciones legales.");
                    self::printClause($pdf, 'QUINTO: DECLARACION SOLEMNE Y APERCIBIMIENTO LEGAL', "Sostiene bajo fe de juramento la veracidad incondicional de los antecedentes expuestos, sometiendose al Art. 210 del Codigo Penal.");
                } else {
                    // Opción A: Estándar Notarial con Apercibimiento Penal Art. 210 CP (4 Cláusulas - Recomendado)
                    self::printClause($pdf, 'PRIMERO: DECLARACION SOLEMNE BAJO FE DE JURAMENTO', "El declarante manifiesta de forma libre, espontanea y bajo juramento de decir verdad ante las leyes de la Republica de Chile.");
                    self::printClause($pdf, 'SEGUNDO: FIJACION Y ACREDITACION DE RESIDENCIA HABITUAL', "Que su residencia fija, permanente y morada habitual corresponde a la ubicada en: {$declDom}, habitando en ella desde hace: {$antiguedad}.");
                    self::printClause($pdf, 'TERCERO: DESTINO Y FINALIDAD DEL INSTRUMENTO', "Que la presente declaracion jurada se extiende para ser presentada ante: {$declFin}.");
                    self::printClause($pdf, 'CUARTO: APERCIBIMIENTO PENAL POR FALSO TESTIMONIO (ART. 210 CP)', "El declarante manifiesta conocer que prestar declaracion jurada falsa ante la autoridad o para efectos publicos constituye delito de perjurio penado por el Articulo 210 del Codigo Penal chileno con penas de presidio menor y multas legales, emitiendo este instrumento bajo su exclusiva responsabilidad (vigencia referencial: 60 dias) mediante firma digital (Ley N° 19.799).");
                }
                break;

            case 'declaracion-jurada-ingresos-informales':
                $modIng = $formData['f_ing_modalidad'] ?? 'opcion_a';
                $activ = $formData['f_ingr_actividad'] ?? 'Comercio independiente y servicios autonomos';
                $montIng = !empty($formData['f_ingr_monto']) ? '$' . number_format($formData['f_ingr_monto'], 0, ',', '.') . ' CLP' : '$950.000 CLP';
                $destIng = $formData['f_ingr_destino'] ?? 'postulacion a creditos y arriendos';
                $antigIng = $formData['f_ing_antiguedad'] ?? 'Mas de 2 anos de ejercicio continuo';

                if ($modIng === 'opcion_b') {
                    // Opción B: Familiar / Acreditación de Carga para Becas y Asignaciones (5 Cláusulas)
                    $aporte = $formData['f_ing_aporte_familiar'] ?? 'Sustentador del hogar destinado a alimentacion y educacion';
                    $progEst = $formData['f_ing_programa_estatal'] ?? 'FUAS / Gratuidad y beneficios socioeconomicos estatales';

                    self::printClause($pdf, 'PRIMERO: DECLARACION SOLEMNE DE ORIGEN DE FONDOS', "El declarante expone bajo juramento percibir ingresos derivados de: {$activ}, con antiguedad de: {$antigIng}.");
                    self::printClause($pdf, 'SEGUNDO: CUANTIFICACION MENSUAL DEL INGRESO PERCIBIDO', "Dichos ingresos corresponden a un promedio liquido mensual disponible de: {$montIng}, sin contrato de subordinacion.");
                    self::printClause($pdf, 'TERCERO: DESTINACION AL SUSTENTO FAMILIAR Y CARGAS', "Los recursos percibidos se destinan prioritariamente a: {$aporte}.");
                    self::printClause($pdf, 'CUARTO: FINALIDAD SOCIOECONOMICA Y BENEFICIOS ESTATALES', "La declaracion jurada se suscribe a efectos de: {$progEst}.");
                    self::printClause($pdf, 'QUINTO: RESPONSABILIDAD PENAL POR PERJURIO (ART. 210 CP)', "Asume plena responsabilidad penal sobre la exactitud de lo expresado, conociendo las sanciones del Art. 210 del Codigo Penal ante declaraciones falsas.");
                } else if ($modIng === 'opcion_c') {
                    // Opción C: Independiente con Respaldo de Movimientos y Transferencias (5 Cláusulas)
                    $dep = $formData['f_ing_depositos'] ?? 'Abonos y transferencias bancarias mensuales acreditables';
                    $costos = $formData['f_ing_costos'] ?? 'Costos operativos e insumos deducibles';

                    self::printClause($pdf, 'PRIMERO: ACTIVIDAD INDEPENDIENTE Y TRAYECTORIA', "El declarante desempena de manera autonoma el rubro de: {$activ}, con trayectoria de: {$antigIng}.");
                    self::printClause($pdf, 'SEGUNDO: FLUJO BRUTO DE INGRESOS Y TRANSFERENCIAS', "Percibe transferencias bancarias y depositos conforme a: {$dep}.");
                    self::printClause($pdf, 'TERCERO: COSTOS OPERATIVOS Y MARGEN NETO ESTIMADO', "Deducidos los gastos operacionales e insumos: {$costos}, fijando un promedio liquido mensual de: {$montIng}.");
                    self::printClause($pdf, 'CUARTO: DESTINO FINANCIERO O ARRENDATICIO', "El instrumento se extiende para acreditar solvencia economica ante: {$destIng}.");
                    self::printClause($pdf, 'QUINTO: VALOR PROBATORIO Y RESPONSABILIDAD PENAL', "Se asume plena responsabilidad civil y penal sobre la legitimidad de las cifras declaradas conforme al Art. 210 del Codigo Penal y Ley N° 19.799.");
                } else {
                    // Opción A: Estándar Notarial con Apercibimiento Penal Art. 210 CP (4 Cláusulas - Recomendado)
                    self::printClause($pdf, 'PRIMERO: DECLARACION SOLEMNE BAJO FE DE JURAMENTO', "El declarante comparece libre, voluntariamente y bajo juramento de decir verdad ante las leyes de la Republica de Chile.");
                    self::printClause($pdf, 'SEGUNDO: DECLARACION DE ACTIVIDADES E INGRESOS PERCIBIDOS', "Que percibe legitimamente ingresos de caracter independiente derivados de: {$activ} por un promedio mensual liquido de: {$montIng}, careciendo de relacion de dependencia laboral subordinada.");
                    self::printClause($pdf, 'TERCERO: DESTINO Y FINALIDAD DEL DOCUMENTO', "Que la presente declaracion jurada se otorga exclusivamente para ser presentada ante: {$destIng}.");
                    self::printClause($pdf, 'CUARTO: APERCIBIMIENTO LEGAL Y RESPONSABILIDAD PENAL (ART. 210 CP)', "El declarante manifiesta tener pleno conocimiento de que falsear antecedentes en una declaracion jurada constituye delito de perjurio sancionado por el Articulo 210 del Codigo Penal con penas de presidio menor y multas legales, asumiendo exclusiva responsabilidad ante la entidad receptora (vigencia referencial: 60 dias) mediante firma electronica (Ley N° 19.799).");
                }
                break;

            case 'anexo-modificacion-contrato':
                $fOrig = $formData['fecha_contrato_original'] ?? date('d-m-Y');
                $modDet = $formData['detalle_modificacion'] ?? ($formData['cambio_acordado'] ?? 'Actualizacion de condiciones laborales, remuneracion y/o jornada');
                $fVig = $formData['fecha_vigencia'] ?? date('d-m-Y');
                self::printClause($pdf, 'PRIMERO: ANTECEDENTES DEL CONTRATO VIGENTE', "Las partes mantienen vigente un Contrato Individual de Trabajo suscrito con fecha {$fOrig}, el cual acuerdan modificar de comun acuerdo conforme al Articulo 11 del Codigo del Trabajo.");
                self::printClause($pdf, 'SEGUNDO: MODIFICACIONES ACORDADAS', "A contar de la fecha de vigencia indicada, se introducen las siguientes modificaciones expresas: {$modDet}.");
                self::printClause($pdf, 'TERCERO: VIGENCIA Y CONTINUIDAD DE DEMAS CLAUSULAS', "Las modificaciones regiran desde el {$fVig}. En todo lo no modificado expresamente, continuaran vigentes e inalteradas las demas estipulaciones del contrato original.");
                self::printClause($pdf, 'CUARTO: REGISTRO ELECTRONICO LABORAL (MI DT)', "El Empleador actualizara el presente anexo en el Registro Electronico Laboral de la Direccion del Trabajo (Ley N° 21.327) y las partes lo suscriben bajo Ley N° 19.799.");
                break;

            case 'pacto-horas-extraordinarias':
                $motivoHe = $formData['motivo_horas_extra'] ?? 'Atencion de necesidades y situaciones temporales de la empresa';
                $topeHe = $formData['horas_max_dia'] ?? '2 horas extraordinarias diarias como maximo';
                $fIniHe = $formData['fecha_inicio'] ?? date('d-m-Y');
                $fFinHe = $formData['fecha_termino'] ?? date('d-m-Y', strtotime('+90 days'));
                self::printClause($pdf, 'PRIMERO: NECESIDAD TRANSITORIA Y OBJETO (ART. 32 CODIGO DEL TRABAJO)', "Conforme al Articulo 32 del Codigo del Trabajo, las partes pactan la ejecucion de horas extraordinarias destinadas a atender: {$motivoHe}, sin perjudicar la salud del Trabajador.");
                self::printClause($pdf, 'SEGUNDO: LIMITE DIARIO Y RECARGO LEGAL DEL 50%', "La jornada extraordinaria tendra un tope de {$topeHe}, pagandose con un recargo minimo del 50% sobre el sueldo convenido para la jornada ordinaria, liquidandose conjuntamente con las remuneraciones del mes respectivo.");
                self::printClause($pdf, 'TERCERO: VIGENCIA MAXIMA TRIMESTRAL (3 MESES)', "El presente pacto tendra vigencia desde el {$fIniHe} hasta el {$fFinHe} (maximo legal de 3 meses), pudiendo renovarse por acuerdo expreso de las partes mientras subsistan las necesidades temporales.");
                self::printClause($pdf, 'CUARTO: REGISTRO DE ASISTENCIA', "Las horas extraordinarias efectivamente laboradas deberan quedar registradas en el sistema oficial de control de asistencia autorizado por la Direccion del Trabajo.");
                break;

            case 'comprobante-feriado-legal':
                $diasSol = $formData['dias_habiles'] ?? '5 dias habiles';
                $fSal = $formData['fecha_salida'] ?? date('d-m-Y');
                $fRet = $formData['fecha_retorno'] ?? date('d-m-Y', strtotime('+7 days'));
                $saldoVac = $formData['saldo_pendiente'] ?? '10 dias habiles';
                self::printClause($pdf, 'PRIMERO: OTORGAMIENTO DE FERIADO ANUAL (ART. 67 CODIGO DEL TRABAJO)', "El Empleador concede y el Trabajador hace uso efectivo de {$diasSol} habiles de feriado legal anual remunerado, computados de lunes a viernes conforme al Articulo 69 del Codigo del Trabajo.");
                self::printClause($pdf, 'SEGUNDO: FECHAS DE SALIDA Y REINCORPORACION', "El periodo de descanso comenzara el dia {$fSal}, debiendo el Trabajador reincorporarse a sus funciones habituales el dia {$fRet}.");
                self::printClause($pdf, 'TERCERO: REMUNERACION INTEGRA Y SALDO DE DIAS', "Durante el feriado el Trabajador percibira su remuneracion integra (Art. 71 CdT). Una vez hecho uso de este periodo, su saldo pendiente sera de {$saldoVac}.");
                self::printClause($pdf, 'CUARTO: CONSTANCIA LEGAL (DS N° 969)', "El presente comprobante digital constituye respaldo oficial del otorgamiento y recepcion conforme del feriado ante eventuales fiscalizaciones de la Direccion del Trabajo.");
                break;

            case 'carta-amonestacion-laboral':
                $hechosAm = $formData['hechos_amonestacion'] ?? 'Incumplimiento de obligaciones contractuales y normas del Reglamento Interno';
                $normaAm = $formData['norma_infringida'] ?? 'Reglamento Interno de Orden, Higiene y Seguridad (RIOHS) y Art. 160 N° 7 CdT';
                $fechaH = $formData['fecha_hechos'] ?? date('d-m-Y');
                self::printClause($pdf, 'PRIMERO: COMUNICACION FORMAL DE AMONESTACION (ART. 154 N° 10 CDT)', "Por la presente se notifica al Trabajador amonestacion escrita formal en razon de los hechos ocurridos con fecha {$fechaH}, consistentes en: {$hechosAm}.");
                self::printClause($pdf, 'SEGUNDO: NORMATIVA INTERNA Y CONTRACTUAL INFRINGIDA', "La conducta descrita contraviene lo dispuesto en {$normaAm}, afectando el normal desarrollo de las funciones encomendadas.");
                self::printClause($pdf, 'TERCERO: EXHORTACION Y APERCIBIMIENTO', "Se insta al Trabajador a corregir de inmediato su desempeno, previniendole que la reiteracion de conductas similares podra dar lugar a las medidas disciplinarias legales correspondientes, incluida la terminacion del contrato.");
                self::printClause($pdf, 'CUARTO: RECEPCION Y DERECHO A DESCARGOS', "La firma del Trabajador acredita exclusivamente la recepcion conforme de esta comunicacion, dejando a salvo su derecho a formular descargos por escrito dentro de 5 dias habiles.");
                break;

            case 'anexo-teletrabajo-ley-21220':
                $distTele = $formData['distribucion_teletrabajo'] ?? 'Modalidad hibrida: 3 dias remotos y 2 dias presenciales';
                $lugarTele = $formData['lugar_teletrabajo'] ?? 'Domicilio particular del Trabajador';
                $asigTele = $formData['asignacion_teletrabajo'] ?? '$35.000 CLP mensuales';
                $desconTele = $formData['desconexion_horas'] ?? '12 horas continuas entre jornadas diarias';
                self::printClause($pdf, 'PRIMERO: PACTO DE TRABAJO A DISTANCIA O TELETRABAJO (LEY N° 21.220)', "Las partes acuerdan modificar la modalidad de prestacion de servicios al regimen de teletrabajo regulado en los Arts. 152 quater G y siguientes del Codigo del Trabajo, bajo distribucion: {$distTele}, ejecutandose desde {$lugarTele}.");
                self::printClause($pdf, 'SEGUNDO: HERRAMIENTAS Y COMPENSACION DE COSTOS OPERACIONALES', "El Empleador proporcionara los equipos tecnologicos necesarios y pagara una asignacion compensatoria mensual de {$asigTele} por costos de internet, energia electrica y conectividad (Art. 152 quater L CdT).");
                self::printClause($pdf, 'TERCERO: DERECHO IRRENUNCIABLE A DESCONEXION DIGITAL', "El Trabajador gozara de un periodo de desconexión digital de al menos {$desconTele}, durante el cual no estara obligado a responder comunicaciones ni requerimientos (Art. 152 quater J CdT).");
                self::printClause($pdf, 'CUARTO: SEGURIDAD LABORAL Y REVERSIBILIDAD', "El Empleador informara los riesgos especificos del puesto remoto y cualquiera de las partes podra volver unilateralmente a modalidad presencial con aviso escrito de 30 dias corridos.");
                break;

            case 'constancia-odi-riesgos-ds44':
                $puestoOdi = $formData['cargo'] ?? ($formData['puesto_trabajo'] ?? 'Cargo operativo / administrativo');
                $riesgosOdi = $formData['riesgos_identificados'] ?? 'Riesgos ergonomicos, caidas al mismo nivel, riesgo electrico y traslado';
                $eppOdi = $formData['epp_entregados'] ?? 'Elementos de Proteccion Personal (EPP) certificados segun matriz de riesgos';
                self::printClause($pdf, 'PRIMERO: CUMPLIMIENTO DE OBLIGACION DE INFORMAR (DS N° 44 Y LEY N° 16.744)', "En cumplimiento del Decreto Supremo N° 44 sobre gestion preventiva de riesgos laborales y la Ley N° 16.744, el Empleador informa oportuna y cabalmente al Trabajador para el puesto de {$puestoOdi}.");
                self::printClause($pdf, 'SEGUNDO: RIESGOS INHERENTES Y MEDIDAS PREVENTIVAS', "Se detallan y explican los riesgos asociados a la labor: {$riesgosOdi}, junto con los metodos de trabajo seguro y protocolos de emergencia.");
                self::printClause($pdf, 'TERCERO: ENTREGA Y USO OBLIGATORIO DE EPP', "Se hace entrega de: {$eppOdi}, obligandose el Trabajador a utilizarlos permanentemente durante la jornada y dar aviso inmediato de cualquier desperfecto.");
                self::printClause($pdf, 'CUARTO: RECEPCION CONFORME', "El Trabajador declara haber recibido la capacitacion e instruccion preventiva completa, comprometiendose a acatar las normas de seguridad e higiene.");
                break;

            case 'acta-entrega-activos-ti':
                $activosDet = $formData['detalle_activos'] ?? 'Notebook corporativo, cargador y tarjeta de acceso (N° serie registrado)';
                $valorAct = $formData['valor_referencial'] ?? 'Valor comercial de reposicion segun inventario interno';
                self::printClause($pdf, 'PRIMERO: ENTREGA MATERIAL DE HERRAMIENTAS DE TRABAJO', "El Empleador entrega al Trabajador en optimo estado de funcionamiento los siguientes activos corporativos: {$activosDet} (valor referencial: {$valorAct}).");
                self::printClause($pdf, 'SEGUNDO: USO EXCLUSIVO Y DEBER DE CUSTODIA', "Los bienes se destinan exclusivamente al desempeno de las funciones laborales, obligandose el Trabajador a custodiarlos con diligencia, sin cederlos a terceros ni instalar software no autorizado.");
                self::printClause($pdf, 'TERCERO: RESTITUCION AL TERMINO DEL CONTRATO', "Al termino de la relacion laboral o ante requerimiento de la empresa, el Trabajador debera restituir integramente los activos en el mismo estado de conservacion, salvo desgaste natural por uso legitimo.");
                self::printClause($pdf, 'CUARTO: RESPONSABILIDAD POR PERDIDA O DANO IMPUTABLE', "En caso de extravio, hurto no denunciado o dano por dolo o negligencia grave, se dejara constancia en acta para efectos de las acciones civiles o acuerdos legales procedentes (Art. 58 CdT).");
                break;

            case 'consentimiento-datos-personales':
                $finDatos = $formData['finalidad_datos'] ?? 'Gestion de recursos humanos, control de asistencia biometrico y seguridad interna';
                $tipoDatos = $formData['categorias_datos'] ?? 'Datos identificatorios, laborales, previsionales, biometricos y/o imagen corporativa';
                self::printClause($pdf, 'PRIMERO: CONSENTIMIENTO INFORMADO (LEYES N° 19.628 Y N° 21.719)', "En conformidad a la Ley N° 19.628 y la Ley N° 21.719 sobre Proteccion de Datos Personales, el Titular otorga consentimiento libre, expreso e informado para el tratamiento de sus datos por el Responsable.");
                self::printClause($pdf, 'SEGUNDO: CATEGORIAS DE DATOS Y FINALIDAD ESPECIFICA', "El tratamiento comprende: {$tipoDatos}, con la finalidad exclusiva y legitima de: {$finDatos}.");
                self::printClause($pdf, 'TERCERO: DERECHOS ARCO Y SEGURIDAD DE LA INFORMACION', "El Titular podra ejercer en todo momento sus derechos de Acceso, Rectificacion, Supresion, Oposicion y Portabilidad (ARCO) mediante solicitud escrita. El Responsable garantiza medidas tecnicas de resguardo y confidencialidad.");
                self::printClause($pdf, 'CUARTO: PLAZO DE CONSERVACION', "Los datos se conservaran unicamente durante la vigencia de la relacion contractual y por los plazos legales de prescripcion laboral, tributaria o previsional aplicables.");
                break;

            case 'acuerdo-sla-dpa':
                $dispSla = $formData['disponibilidad_sla'] ?? '99.5% mensual (Uptime) con atencion critica en 2 horas';
                $multaSla = $formData['penalidad_sla'] ?? 'Descuento proporcional de 2% por cada punto bajo el SLA comprometido';
                $dpaAlc = $formData['alcance_dpa'] ?? 'Tratamiento de datos por encargo exclusivo bajo Ley N° 21.719';
                self::printClause($pdf, 'PRIMERO: ACUERDOS DE NIVEL DE SERVICIO (SLA)', "El Proveedor compromete los siguientes estandares objetivos de continuidad y soporte: {$dispSla}.");
                self::printClause($pdf, 'SEGUNDO: CREDITO DE SERVICIO Y PENALIDADES', "El incumplimiento injustificado de los umbrales SLA generara automaticamente a favor del Cliente: {$multaSla}, deducible de la facturacion mensual.");
                self::printClause($pdf, 'TERCERO: ENCARGADO DE TRATAMIENTO DE DATOS (DPA — LEY N° 21.719)', "En calidad de Encargado del Tratamiento, el Proveedor procesara datos personales unicamente bajo instrucciones documentadas del Cliente: {$dpaAlc}, prohibiendose subcontratacion o transferencia internacional sin autorizacion.");
                self::printClause($pdf, 'CUARTO: NOTIFICACION DE BRECHAS Y CONFIDENCIALIDAD', "Ante cualquier incidente de seguridad, el Proveedor notificara al Cliente dentro de 24 horas corridas y colaborara en su mitigacion integral.");
                break;

            case 'declaracion-conflicto-intereses-compliance':
                $relDecl = $formData['declaracion_vinculos'] ?? 'No poseer participacion societaria ni parentesco con clientes, proveedores o funcionarios relacionados';
                $progComp = $formData['modelo_prevencion'] ?? 'Modelo de Prevencion de Delitos Ley N° 20.393 y Ley N° 21.595';
                self::printClause($pdf, 'PRIMERO: COMPROMISO DE PROBIDAD Y COMPLIANCE (LEYES N° 20.393 Y N° 21.595)', "El Declarante manifiesta conocer y adherir irrestrictamente al {$progComp}, comprometiendose a actuar con absoluta integridad y prevenir delitos economicos, cohecho, lavado de activos y administracion desleal.");
                self::printClause($pdf, 'SEGUNDO: DECLARACION DE CONFLICTO DE INTERESES', "Bajo fe de juramento, el Declarante senala respecto de eventuales conflictos de intereses: {$relDecl}.");
                self::printClause($pdf, 'TERCERO: DEBER DE ACTUALIZACION INMEDIATA', "Si en el futuro surgiere cualquier vinculacion o interes susceptible de generar conflicto real o aparente, el Declarante se obliga a informarlo por escrito dentro de 5 dias habiles al Oficial de Cumplimiento.");
                self::printClause($pdf, 'CUARTO: RESPONSABILIDAD LEGAL Y SANCIONES', "La omision o falsedad en esta declaracion constituira incumplimiento grave de obligaciones contractuales y de probidad, dando lugar a las responsabilidades civiles, laborales y penales correspondientes.");
                break;

            case 'compraventa-bienes-muebles':
                $bienesDet = $formData['detalle_bienes'] ?? 'Maquinaria, equipamiento o insumos comerciales individualizados';
                $precioBm = $formData['precio_total'] ?? '$2.500.000 CLP + IVA';
                $garBm = $formData['garantia_bienes'] ?? '6 meses por defectos de fabricacion o funcionamiento';
                self::printClause($pdf, 'PRIMERO: OBJETO DE LA COMPRAVENTA MERCANTIL', "El Vendedor vende, cede y transfiere al Comprador, quien compra y acepta para si, los siguientes bienes muebles corporales: {$bienesDet}, libres de prendas, embargos y gravamenes.");
                self::printClause($pdf, 'SEGUNDO: PRECIO, FACTURACION Y FORMA DE PAGO', "El precio total convenido asciende a {$precioBm}, pagadero mediante transferencia bancaria o documento mercantil contra emision de la factura electronica SII respectiva.");
                self::printClause($pdf, 'TERCERO: ENTREGA MATERIAL, RIESGOS Y GARANTIA', "La entrega se efectuara en el domicilio acordado mediante guia de despacho. El Vendedor otorga garantia tecnica de: {$garBm}.");
                self::printClause($pdf, 'CUARTO: JURISDICCION COMERCIAL', "El contrato se rige por el Codigo de Comercio y Codigo Civil de Chile, fijando las partes domicilio en Santiago y prorroga de competencia ante sus Juzgados Civiles.");
                break;

            case 'orden-compra-aceptacion-comercial':
                $ocNum = $formData['numero_oc'] ?? ('OC-' . date('Ymd'));
                $alcOc = $formData['alcance_propuesta'] ?? 'Ejecucion de servicios profesionales / suministro segun propuesta comercial aprobada';
                $montoOc = $formData['monto_total'] ?? '$1.500.000 CLP + IVA';
                $plazoOc = $formData['plazo_entrega'] ?? '30 dias corridos desde la aprobacion';
                self::printClause($pdf, 'PRIMERO: FORMALIZACION DE ORDEN DE COMPRA Y PROPUESTA (ART. 97 C. DE COMERCIO)', "Mediante el presente instrumento (Ref. {$ocNum}), el Cliente acepta pura y simplemente la propuesta comercial del Proveedor relativa a: {$alcOc}, perfeccionandose el consentimiento conforme al Art. 97 del Codigo de Comercio.");
                self::printClause($pdf, 'SEGUNDO: MONTO TOTAL Y CONDICIONES DE PAGO', "El valor total de la contratacion asciende a {$montoOc}, pagadero contra entrega conforme y emision de la Factura Electronica (DTE 33) correspondiente.");
                self::printClause($pdf, 'TERCERO: PLAZO DE ENTREGA Y RECEPCION CONFORME', "El Proveedor ejecutara y entregara lo contratado dentro de: {$plazoOc}, sujeto a aprobacion tecnica del Cliente.");
                self::printClause($pdf, 'CUARTO: FUERZA OBLIGATORIA Y DOMICILIO', "Suscrita electronicamente bajo Ley N° 19.799, esta Orden de Compra constituye contrato vinculante entre las partes, quienes fijan domicilio en Santiago.");
                break;

            default:
                // Soporte para Plantillas Propias de Empresa (company_templates con variables dinámicas)
                $customBody = $formData['f_custom_body'] ?? '';
                if (empty($customBody) && !empty($formData['company_template_id'])) {
                    try {
                        $pdoDb = Database::getInstance();
                        $stmtC = $pdoDb->prepare("SELECT cuerpo_texto FROM company_templates WHERE id = ?");
                        $stmtC->execute([(int)$formData['company_template_id']]);
                        $customBody = $stmtC->fetchColumn() ?: '';
                    } catch (\Throwable $e) {}
                }

                if (!empty($customBody)) {
                    // Reemplazar variables dinámicas {{VARIABLE}} con los datos de la fila/formulario
                    $bodyRendered = preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', function($m) use ($formData) {
                        $key = $m[1];
                        $val = $formData[$key] ?? ($formData[strtolower($key)] ?? ($formData[strtoupper($key)] ?? null));
                        if ($val !== null) return (string)$val;
                        // Mapeos comunes
                        $kLower = strtolower($key);
                        if ($kLower === 'nombre') return $formData['f_trabajador_nombre'] ?? ($formData['nombre'] ?? '');
                        if ($kLower === 'rut') return $formData['f_trabajador_rut'] ?? ($formData['rut'] ?? '');
                        if ($kLower === 'email' || $kLower === 'correo') return $formData['f_trabajador_email'] ?? ($formData['email'] ?? '');
                        if ($kLower === 'cargo') return $formData['f_trabajador_cargo'] ?? ($formData['cargo'] ?? '');
                        if ($kLower === 'sueldo') return $formData['f_trabajador_sueldo'] ?? ($formData['sueldo'] ?? '');
                        if ($kLower === 'empresa_razon_social' || $kLower === 'empresa') return $formData['f_empleador_razon'] ?? '';
                        if ($kLower === 'empresa_rut') return $formData['f_empleador_rut'] ?? '';
                        return $m[0];
                    }, $customBody);

                    // Imprimir párrafos del cuerpo personalizado
                    $paragraphs = preg_split('/\r\n\r\n|\n\n/', $bodyRendered);
                    foreach ($paragraphs as $pIdx => $pText) {
                        $pText = trim($pText);
                        if (empty($pText)) continue;
                        // Si empieza con título de cláusula (ej: "PRIMERO:", "CLÁUSULA PRIMERA:")
                        if (preg_match('/^([A-ZÁÉÍÓÚÑ0-9\s\.\:\-]+?\:)\s*(.*)$/us', $pText, $pMatches)) {
                            self::printClause($pdf, trim($pMatches[1]), trim($pMatches[2]));
                        } else {
                            if (self::$collectedClauses !== null) {
                                self::$collectedClauses[] = [
                                    'index' => self::$clauseSeqIndex++,
                                    'title' => '',
                                    'text' => $pText,
                                    'excluded' => false,
                                    'is_custom' => false
                                ];
                            } else {
                                $pdf->SetFont('Arial', '', 8.8);
                                $pdf->SetTextColor(30, 41, 59);
                                $pdf->MultiCell(0, 4.2, utf8_decode($pText));
                                $pdf->Ln(2.5);
                            }
                        }
                    }
                } else {
                    self::printClause($pdf, 'PRIMERO: ANTECEDENTES Y OBJETO', "Las partes formalizan el presente instrumento de " . $doc['titulo'] . ", reconociéndole plena fuerza obligatoria al amparo del principio de autonomía de la voluntad consagrado en el Artículo 1545 del Código Civil chileno.");
                    self::printClause($pdf, 'SEGUNDO: CUMPLIMIENTO Y BUENA FE', "Las partes se obligan a ejecutar fielmente las estipulaciones contenidas en este contrato con estricta sujeción al principio de buena fe legal.");
                }
                break;
        }

        // SOL-0520: Cláusulas adicionales personalizadas por el cliente para este documento
        $customClauses = $formData['custom_clauses'] ?? [];
        if (is_array($customClauses)) {
            foreach ($customClauses as $idx => $cClause) {
                if (!is_array($cClause)) continue;
                $cTitle = trim((string)($cClause['title'] ?? ''));
                $cBody  = trim((string)($cClause['body'] ?? ''));
                if ($cBody === '') continue;
                if ($cTitle === '') {
                    $cTitle = 'CLAUSULA ADICIONAL ' . ($idx + 1);
                }
                self::printClause($pdf, $cTitle, $cBody, true);
            }
        }
    }

    private static function normalizeClauseTitle(string $title): string {
        $map = ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n','Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','Ñ'=>'n','°'=>' '];
        $s = strtr($title, $map);
        $s = mb_strtolower($s, 'UTF-8');
        $s = preg_replace('/^(clausula\s+|declaracion\s+|seccion\s+)?(primera|segunda|tercera|cuarta|quinta|sexta|septima|octava|novena|decima(\s+primera|\s+segunda)?|primero|segundo|tercero|cuarto|quinto|sexto|septimo|octavo|noveno|decimo(\s+primero|\s+segundo)?|\d+\s*[\.\-\)])\s*[:\.\-]?\s*/u', '', $s);
        $s = preg_replace('/[^a-z0-9\s]/', ' ', $s);
        $s = preg_replace('/\s+/', ' ', trim($s));
        return $s;
    }

    private static function isClauseExcluded(string $title, int $seqIdx): bool {
        if (empty(self::$excludedClauses)) return false;
        $normTarget = self::normalizeClauseTitle($title);
        $targetWords = array_values(array_filter(explode(' ', $normTarget), fn($w) => strlen($w) >= 4));

        foreach (self::$excludedClauses as $item) {
            $exTitle = is_array($item) ? (string)($item['title'] ?? '') : (string)$item;
            $exIdx   = is_array($item) && isset($item['index']) ? (int)$item['index'] : -1;
            $normEx  = self::normalizeClauseTitle($exTitle);
            if ($normEx === '' || $normTarget === '') continue;

            if ($normEx === $normTarget || strpos($normTarget, $normEx) !== false || strpos($normEx, $normTarget) !== false) {
                return true;
            }

            // Coincidencia de palabras clave significativas (ej. cuando el visor resume 2 cláusulas o cambia el orden ordinal)
            $exWords = array_values(array_filter(explode(' ', $normEx), fn($w) => strlen($w) >= 4));
            $common = array_intersect($targetWords, $exWords);
            if (count($common) >= 2 || ($exIdx === $seqIdx && count($common) >= 1)) {
                return true;
            }
        }
        return false;
    }

    private static function printClause($pdf, $title, $text, bool $allowAlways = false) {
        $currentIdx = self::$clauseSeqIndex++;
        $isExcluded = (!$allowAlways && self::isClauseExcluded((string)$title, $currentIdx));

        if (self::$collectedClauses !== null) {
            self::$collectedClauses[] = [
                'index' => $currentIdx,
                'title' => (string)$title,
                'text' => (string)$text,
                'excluded' => $isExcluded,
                'is_custom' => $allowAlways
            ];
            return;
        }

        if ($isExcluded) {
            return;
        }

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(15, 42, 74);
        $pdf->MultiCell(0, 4.5, utf8_decode($title), 0, 'L');
        
        $pdf->SetFont('Arial', '', 8.8);
        $pdf->SetTextColor(30, 41, 59);
        $pdf->MultiCell(0, 4.2, utf8_decode($text));
        $pdf->Ln(2.5);
    }

    private static function mesEnEspanol($mesNum) {
        $meses = [
            '01' => 'enero', '02' => 'febrero', '03' => 'marzo', '04' => 'abril',
            '05' => 'mayo', '06' => 'junio', '07' => 'julio', '08' => 'agosto',
            '09' => 'septiembre', '10' => 'octubre', '11' => 'noviembre', '12' => 'diciembre'
        ];
        return $meses[$mesNum] ?? 'mes';
    }

    private static function montoEnPalabras(int $num): string {
        if ($num <= 0) return 'cero pesos';
        $unidades = ['', 'un', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve'];
        $especiales = ['diez', 'once', 'doce', 'trece', 'catorce', 'quince', 'dieciséis', 'diecisiete', 'dieciocho', 'diecinueve'];
        $decenas = ['', '', 'veinte', 'treinta', 'cuarenta', 'cincuenta', 'sesenta', 'setenta', 'ochenta', 'noventa'];
        $centenas = ['', 'ciento', 'doscientos', 'trescientos', 'cuatrocientos', 'quinientos', 'seiscientos', 'setecientos', 'ochocientos', 'novecientos'];
        $convMenor1000 = function (int $x) use ($unidades, $especiales, $decenas, $centenas): string {
            if ($x === 0) return '';
            if ($x === 100) return 'cien';
            $res = '';
            $c = intdiv($x, 100);
            $rest = $x % 100;
            if ($c > 0) $res .= $centenas[$c] . ($rest > 0 ? ' ' : '');
            if ($rest >= 10 && $rest <= 19) return $res . $especiales[$rest - 10];
            $d = intdiv($rest, 10);
            $u = $rest % 10;
            if ($d === 2 && $u > 0) return $res . 'veinti' . $unidades[$u];
            if ($d > 0) $res .= $decenas[$d] . ($u > 0 ? ' y ' : '');
            if ($u > 0) $res .= $unidades[$u];
            return $res;
        };
        $millones = intdiv($num, 1000000);
        $miles = intdiv($num % 1000000, 1000);
        $resto = $num % 1000;
        $txt = '';
        if ($millones > 0) $txt .= ($millones === 1 ? 'un millón' : $convMenor1000($millones) . ' millones');
        if ($miles > 0) $txt .= ($txt ? ' ' : '') . ($miles === 1 ? 'mil' : $convMenor1000($miles) . ' mil');
        if ($resto > 0) $txt .= ($txt ? ' ' : '') . $convMenor1000($resto);
        return (trim($txt) ?: 'cero') . ' pesos';
    }
}
