<?php

namespace App\Services;

use App\Models\ComprobanteElectronico;
use App\Models\ComunicacionBaja;
use App\Models\Empresa;
use App\Models\ResumenDiario;
use App\Models\SerieDocumento;
use App\Models\Venta;
use Carbon\Carbon;
use Greenter\Model\Client\Client;
use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company;
use Greenter\Model\Sale\Invoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\SaleDetail;
use Greenter\See;
use Greenter\Ws\Services\SunatEndpoints;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Servicio principal de integración con SUNAT vía Greenter 5.x.
 *
 * Soporta:
 * - Entorno Beta / Producción
 * - Certificado PEM
 * - Certificado PFX (se convierte a PEM en runtime)
 * - Generación de XML firmado
 * - Envío a SUNAT
 * - Procesamiento de CDR
 * - Boletas / Facturas
 */
class SunatService
{
    protected ?Empresa $empresa = null;
    protected ?See $see = null;

    private const BETA_SOL_USER = 'MODDATOS';
    private const BETA_SOL_PASSWORD = 'moddatos';

    public function __construct()
    {
        $this->empresa = Empresa::first();
    }

    protected function requireEmpresa(): Empresa
    {
        $empresa = $this->empresa ?? Empresa::first();

        if (!$empresa) {
            throw new RuntimeException('No existe una empresa configurada para facturación electrónica.');
        }

        $this->empresa = $empresa;

        return $empresa;
    }

    /**
     * Inicializa Greenter con certificado, servicio y credenciales.
     */
    protected function getSee(): See
    {
        if ($this->see instanceof See) {
            return $this->see;
        }

        $empresa = $this->requireEmpresa();

        $see = new See();

        // Certificado digital: soporta PEM y PFX
        $certificatePem = $this->loadCertificatePem($empresa);
        $see->setCertificate($certificatePem);

        // Servicio SUNAT
        $endpoint = $empresa->sunat_modo === 'produccion'
            ? SunatEndpoints::FE_PRODUCCION
            : SunatEndpoints::FE_BETA;

        $see->setService($endpoint);

        // Credenciales SOL / Beta
        $this->applyCredentials($see, $empresa);

        $this->see = $see;

        return $see;
    }

    /**
     * Aplica credenciales según modo.
     *
     * En Beta se usa:
     * - Usuario: MODDATOS
     * - Clave: moddatos
     *
     * En Producción se usa lo guardado en BD.
     */
    protected function applyCredentials(See $see, Empresa $empresa): void
    {
        $ruc = $this->normalizeRuc((string) $empresa->ruc_nit);

        if ($ruc === '') {
            throw new RuntimeException('La empresa no tiene RUC configurado.');
        }

        if ($empresa->sunat_modo === 'beta') {
            if (method_exists($see, 'setClaveSOL')) {
                $see->setClaveSOL($ruc, self::BETA_SOL_USER, self::BETA_SOL_PASSWORD);
                return;
            }

            if (method_exists($see, 'setCredentials')) {
                $see->setCredentials($ruc . self::BETA_SOL_USER, self::BETA_SOL_PASSWORD);
                return;
            }

            throw new RuntimeException('La clase Greenter\\See no soporta un método para credenciales SOL.');
        }

        $usuarioSol = trim((string) ($empresa->sunat_usuario_sol ?? ''));
        $claveSol = trim((string) ($empresa->sunat_clave_sol ?? ''));

        if ($usuarioSol === '' || $claveSol === '') {
            throw new RuntimeException('Faltan credenciales SOL de producción en la configuración de la empresa.');
        }

        // Si la UI guarda el usuario como "RUC + MODDATOS", lo normalizamos para setClaveSOL.
        $usuarioNormalizado = $this->normalizeSolUsuario($usuarioSol, $ruc);

        if (method_exists($see, 'setClaveSOL')) {
            $see->setClaveSOL($ruc, $usuarioNormalizado, $claveSol);
            return;
        }

        if (method_exists($see, 'setCredentials')) {
            $see->setCredentials($usuarioSol, $claveSol);
            return;
        }

        throw new RuntimeException('La clase Greenter\\See no soporta un método para credenciales SOL.');
    }

    /**
     * Construye la entidad Company de Greenter.
     */
    protected function buildCompany(): Company
    {
        $empresa = $this->requireEmpresa();

        return (new Company())
            ->setRuc($this->normalizeRuc((string) $empresa->ruc_nit))
            ->setRazonSocial((string) $empresa->razon_social)
            ->setNombreComercial((string) ($empresa->nombre_comercial ?: $empresa->razon_social))
            ->setAddress(
                (new Address())
                    ->setUbigueo((string) ($empresa->ubigeo ?: '150101'))
                    ->setDepartamento((string) ($empresa->departamento ?: 'LIMA'))
                    ->setProvincia((string) ($empresa->provincia ?: 'LIMA'))
                    ->setDistrito((string) ($empresa->distrito ?: 'LIMA'))
                    ->setUrbanizacion('-')
                    ->setCodLocal('0000')
                    ->setDireccion((string) ($empresa->direccion ?: 'Sin dirección'))
            );
    }

    /**
     * Genera comprobante electrónico (Factura o Boleta) a partir de una venta.
     */
    public function emitirComprobante(Venta $venta, string $tipoDocumento = '03'): ComprobanteElectronico
    {
        $empresa = $this->requireEmpresa();

        $venta->loadMissing(['cliente', 'detalles.producto', 'user']);

        if (!in_array($tipoDocumento, ['01', '03'], true)) {
            throw new RuntimeException('Tipo de documento inválido. Solo se permite 01 o 03.');
        }

        // Validación mínima para factura
        if ($tipoDocumento === '01') {
            if (!$venta->cliente || strtoupper((string) $venta->cliente->tipo_documento) !== 'RUC') {
                throw new RuntimeException('Para emitir Factura el cliente debe tener RUC válido.');
            }
        }

        $numeracion = SerieDocumento::siguienteNumero($tipoDocumento);

        $comprobante = ComprobanteElectronico::create([
            'venta_id' => $venta->id,
            'tipo_documento' => $tipoDocumento,
            'serie' => $numeracion['serie'],
            'numero' => $numeracion['numero'],
            'numero_completo' => $numeracion['completo'],
            'emisor_ruc' => $this->normalizeRuc((string) $empresa->ruc_nit),
            'emisor_razon_social' => (string) $empresa->razon_social,
            'receptor_tipo_doc' => $this->getReceptorTipoDoc($venta, $tipoDocumento),
            'receptor_numero_doc' => (string) ($venta->cliente?->documento ?: '00000000'),
            'receptor_razon_social' => (string) ($venta->cliente?->nombre_completo ?: 'CLIENTE GENERICO'),
            'receptor_direccion' => $venta->cliente?->direccion,
            'receptor_email' => $venta->cliente?->email,
            'fecha_emision' => $venta->fecha_venta->toDateString(),
            'hora_emision' => $venta->fecha_venta->toTimeString(),
            'moneda' => (string) ($empresa->codigo_moneda ?: 'PEN'),
            'total_gravadas' => $venta->subtotal,
            'total_igv' => $venta->impuesto,
            'total_descuentos' => $venta->descuento,
            'importe_total' => $venta->total,
            'importe_letras' => $this->numeroALetras((float) $venta->total) . ' SOLES',
            'estado_sunat' => 'pendiente',
            'user_id' => auth()->id() ?? $venta->user_id,
        ]);

        $venta->update(['comprobante_electronico_id' => $comprobante->id]);

        return $comprobante;
    }

    /**
     * Envía el comprobante a SUNAT y procesa el CDR.
     */
    public function enviarASunat(ComprobanteElectronico $comprobante): array
    {
        try {
            $see = $this->getSee();
            $venta = $comprobante->venta()->with(['cliente', 'detalles.producto', 'user'])->first();

            if (!$venta) {
                throw new RuntimeException('No se encontró la venta asociada al comprobante.');
            }

            $invoice = $this->buildInvoice($comprobante, $venta);

            // XML firmado
            $xml = $see->getXmlSigned($invoice);

            // Guardamos el XML firmado
            $xmlPath = $this->guardarXml($comprobante, $xml);
            $comprobante->xml_path = $xmlPath;

            // Guardamos un hash técnico del XML firmado
            $comprobante->hash = hash('sha256', $xml);

            // Enviar a SUNAT
            $result = $see->send($invoice);

            $comprobante->fecha_envio_sunat = now();
            $comprobante->intentos_envio = (int) $comprobante->intentos_envio + 1;

            if ($result->isSuccess()) {
                $cdrResponse = $result->getCdrResponse();

                if ($cdrResponse) {
                    $cdrZip = $result->getCdrZip();
                    if ($cdrZip) {
                        $cdrPath = $this->guardarCdr($comprobante, $cdrZip);
                        $comprobante->cdr_path = $cdrPath;
                    }

                    $comprobante->estado_sunat = 'aceptado';
                    $comprobante->codigo_respuesta_sunat = $cdrResponse->getCode();
                    $comprobante->mensaje_sunat = $cdrResponse->getDescription();
                } else {
                    $comprobante->estado_sunat = 'aceptado';
                    $comprobante->codigo_respuesta_sunat = null;
                    $comprobante->mensaje_sunat = 'SUNAT aceptó el comprobante, pero no devolvió CDR.';
                }

                $comprobante->qr_data = $this->buildQrData($comprobante);
                $comprobante->save();

                return [
                    'success' => true,
                    'codigo' => $comprobante->codigo_respuesta_sunat,
                    'mensaje' => $comprobante->mensaje_sunat,
                ];
            }

            $error = $result->getError();

            $comprobante->estado_sunat = 'rechazado';
            $comprobante->codigo_respuesta_sunat = $error?->getCode();
            $comprobante->mensaje_sunat = $error?->getMessage() ?? 'Error desconocido de SUNAT';
            $comprobante->save();

            return [
                'success' => false,
                'codigo' => $comprobante->codigo_respuesta_sunat,
                'mensaje' => $comprobante->mensaje_sunat,
            ];
        } catch (Throwable $e) {
            $comprobante->estado_sunat = 'excepcion';
            $comprobante->mensaje_sunat = $e->getMessage();
            $comprobante->intentos_envio = (int) $comprobante->intentos_envio + 1;
            $comprobante->save();

            return [
                'success' => false,
                'codigo' => 'EXC',
                'mensaje' => $e->getMessage(),
            ];
        }
    }

    /**
     * Construye la entidad Invoice (Factura/Boleta) de Greenter.
     */
    protected function buildInvoice(ComprobanteElectronico $comprobante, Venta $venta): Invoice
    {
        $client = (new Client())
            ->setTipoDoc((string) $comprobante->receptor_tipo_doc)
            ->setNumDoc((string) $comprobante->receptor_numero_doc)
            ->setRznSocial((string) $comprobante->receptor_razon_social);

        if (!empty($comprobante->receptor_direccion)) {
            $client->setAddress(
                (new Address())->setDireccion((string) $comprobante->receptor_direccion)
            );
        }

        $invoice = (new Invoice())
            ->setUblVersion('2.1')
            ->setTipoOperacion('0101')
            ->setTipoDoc((string) $comprobante->tipo_documento)
            ->setSerie((string) $comprobante->serie)
            ->setCorrelativo((string) $comprobante->numero)
            ->setFechaEmision(
                Carbon::parse($comprobante->fecha_emision)->setTimeFromTimeString((string) $comprobante->hora_emision)
            )
            ->setTipoMoneda((string) $comprobante->moneda)
            ->setCompany($this->buildCompany())
            ->setClient($client)
            ->setMtoOperGravadas((float) $comprobante->total_gravadas)
            ->setMtoIGV((float) $comprobante->total_igv)
            ->setTotalImpuestos((float) $comprobante->total_igv)
            ->setValorVenta((float) $comprobante->total_gravadas)
            ->setSubTotal((float) ($comprobante->total_gravadas + $comprobante->total_igv))
            ->setMtoImpVenta((float) $comprobante->importe_total);

        $details = [];

        foreach ($venta->detalles as $d) {
            $cantidad = (float) $d->cantidad;
            $precioUnitario = (float) $d->precio_unitario;

            // Precio con IGV -> valor unitario sin IGV
            $valorUnitario = round($precioUnitario / 1.18, 4);
            $valorVenta = round($valorUnitario * $cantidad, 2);
            $igv = round($valorVenta * 0.18, 2);

            $details[] = (new SaleDetail())
                ->setCodProducto((string) $d->codigo)
                ->setUnidad('NIU')
                ->setDescripcion((string) $d->descripcion)
                ->setCantidad($cantidad)
                ->setMtoValorUnitario($valorUnitario)
                ->setMtoValorVenta($valorVenta)
                ->setMtoBaseIgv($valorVenta)
                ->setPorcentajeIgv(18.00)
                ->setIgv($igv)
                ->setTipAfeIgv('10')
                ->setTotalImpuestos($igv)
                ->setMtoPrecioUnitario($precioUnitario);
        }

        $invoice->setDetails($details);

        $invoice->setLegends([
            (new Legend())->setCode('1000')->setValue((string) $comprobante->importe_letras),
        ]);

        return $invoice;
    }

    /**
     * Genera y guarda una Nota de Crédito asociada a una venta.
     * (Mantiene la lógica existente del proyecto; no envía aún a SUNAT.)
     */
    public function emitirNotaCredito(Venta $venta, string $motivo, string $codigoMotivo = '01'): ComprobanteElectronico
    {
        $empresa = $this->requireEmpresa();

        if (!$venta->comprobanteElectronico) {
            throw new RuntimeException('La venta no tiene comprobante electrónico para anular.');
        }

        $comprobanteOrigen = $venta->comprobanteElectronico;
        $tipoNota = '07';

        $numeracion = SerieDocumento::siguienteNumero(
            $tipoNota,
            $comprobanteOrigen->tipo_documento === '01' ? 'FC01' : 'BC01'
        );

        $nc = ComprobanteElectronico::create([
            'venta_id' => $venta->id,
            'tipo_documento' => $tipoNota,
            'serie' => $numeracion['serie'],
            'numero' => $numeracion['numero'],
            'numero_completo' => $numeracion['completo'],
            'emisor_ruc' => $this->normalizeRuc((string) $empresa->ruc_nit),
            'emisor_razon_social' => (string) $empresa->razon_social,
            'receptor_tipo_doc' => $comprobanteOrigen->receptor_tipo_doc,
            'receptor_numero_doc' => $comprobanteOrigen->receptor_numero_doc,
            'receptor_razon_social' => $comprobanteOrigen->receptor_razon_social,
            'fecha_emision' => now()->toDateString(),
            'hora_emision' => now()->toTimeString(),
            'moneda' => $comprobanteOrigen->moneda,
            'total_gravadas' => $comprobanteOrigen->total_gravadas,
            'total_igv' => $comprobanteOrigen->total_igv,
            'importe_total' => $comprobanteOrigen->importe_total,
            'importe_letras' => $comprobanteOrigen->importe_letras,
            'doc_referencia_tipo' => $comprobanteOrigen->tipo_documento,
            'doc_referencia_serie_numero' => $comprobanteOrigen->numero_completo,
            'codigo_motivo_nc' => $codigoMotivo,
            'motivo_referencia' => $motivo,
            'estado_sunat' => 'pendiente',
            'user_id' => auth()->id(),
        ]);

        return $nc;
    }

    /**
     * Genera un resumen diario de boletas aceptadas.
     * (La integración de envío a SUNAT puede añadirse luego.)
     */
    public function generarResumenDiario(Carbon $fecha): ResumenDiario
    {
        $boletas = ComprobanteElectronico::boletas()
            ->whereDate('fecha_emision', $fecha)
            ->where('estado_sunat', 'aceptado')
            ->get();

        if ($boletas->isEmpty()) {
            throw new RuntimeException("No hay boletas aceptadas para la fecha {$fecha->toDateString()}");
        }

        $correlativo = ResumenDiario::whereDate('fecha_generacion', now())->count() + 1;
        $identificador = 'RC-' . now()->format('Ymd') . '-' . str_pad($correlativo, 3, '0', STR_PAD_LEFT);

        $resumen = ResumenDiario::create([
            'identificador' => $identificador,
            'fecha_resumen' => $fecha->toDateString(),
            'fecha_generacion' => now()->toDateString(),
            'cantidad_comprobantes' => $boletas->count(),
            'total_general' => $boletas->sum('importe_total'),
            'estado_sunat' => 'pendiente',
            'user_id' => auth()->id(),
        ]);

        return $resumen;
    }

    // ============= Métodos utilitarios =============

    protected function getReceptorTipoDoc(Venta $venta, string $tipoDoc): string
    {
        if ($tipoDoc === '01') {
            return '6';
        }

        if (!$venta->cliente) {
            return '0';
        }

        return match (strtoupper((string) $venta->cliente->tipo_documento)) {
            'RUC' => '6',
            'DNI' => '1',
            'CE' => '4',
            'PASAPORTE' => '7',
            default => '0',
        };
    }

    protected function loadCertificatePem(Empresa $empresa): string
    {
        $relativePath = (string) ($empresa->sunat_certificado_path ?? '');

        if ($relativePath === '') {
            throw new RuntimeException('No se encontró el certificado digital. Sube tu certificado en Configuración → SUNAT');
        }

        if (!Storage::exists($relativePath)) {
            throw new RuntimeException('No se encontró el certificado digital. Sube tu certificado en Configuración → SUNAT');
        }

        $contents = Storage::get($relativePath);
        $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));

        // PFX / P12 -> convertir a PEM en runtime
        if (in_array($extension, ['pfx', 'p12'], true)) {
            return $this->convertPfxToPem($contents, (string) ($empresa->sunat_certificado_password ?? ''));
        }

        // PEM directo
        $this->validatePemContent($contents);

        return $contents;
    }

    protected function convertPfxToPem(string $pfxContents, string $password): string
    {
        if (!function_exists('openssl_pkcs12_read')) {
            throw new RuntimeException('Tu servidor no tiene habilitada la extensión OpenSSL requerida para leer archivos PFX.');
        }

        if ($password === '') {
            throw new RuntimeException('El archivo PFX requiere contraseña y no fue configurada.');
        }

        $certs = [];
        $ok = openssl_pkcs12_read($pfxContents, $certs, $password);

        if (!$ok) {
            throw new RuntimeException('No se pudo abrir el archivo PFX. Verifica la contraseña del certificado.');
        }

        $privateKey = trim((string) ($certs['pkey'] ?? ''));
        $certificate = trim((string) ($certs['cert'] ?? ''));

        if ($privateKey === '' || $certificate === '') {
            throw new RuntimeException('El archivo PFX no contiene clave privada y/o certificado válidos.');
        }

        $pem = $privateKey . PHP_EOL . $certificate;
        $this->validatePemContent($pem);

        return $pem;
    }

    protected function validatePemContent(string $pem): void
    {
        if (!str_contains($pem, 'BEGIN CERTIFICATE')) {
            throw new RuntimeException('El archivo PEM no contiene un certificado X509 válido.');
        }

        if (
            !str_contains($pem, 'BEGIN PRIVATE KEY') &&
            !str_contains($pem, 'BEGIN RSA PRIVATE KEY')
        ) {
            throw new RuntimeException('El archivo PEM no contiene la clave privada. Debe incluir certificado y clave.');
        }
    }

    protected function normalizeRuc(string $ruc): string
    {
        return preg_replace('/\D+/', '', $ruc) ?? '';
    }

    /**
     * Normaliza el usuario SOL para setClaveSOL.
     * Si la UI guarda "RUC + MODDATOS", extrae solo el sufijo.
     */
    protected function normalizeSolUsuario(string $usuarioSol, string $ruc): string
    {
        $usuarioSol = trim($usuarioSol);

        if ($usuarioSol === '') {
            return '';
        }

        if (str_starts_with($usuarioSol, $ruc)) {
            $suffix = substr($usuarioSol, strlen($ruc));
            return $suffix !== '' ? $suffix : self::BETA_SOL_USER;
        }

        return $usuarioSol;
    }

    protected function guardarXml(ComprobanteElectronico $c, string $xml): string
    {
        $dir = 'sunat/xml/' . date('Y/m');
        Storage::makeDirectory($dir);

        $filename = "{$c->emisor_ruc}-{$c->tipo_documento}-{$c->numero_completo}.xml";
        $path = "$dir/$filename";

        Storage::put($path, $xml);

        return $path;
    }

    protected function guardarCdr(ComprobanteElectronico $c, string $cdrZip): string
    {
        $dir = 'sunat/cdr/' . date('Y/m');
        Storage::makeDirectory($dir);

        $filename = "R-{$c->emisor_ruc}-{$c->tipo_documento}-{$c->numero_completo}.zip";
        $path = "$dir/$filename";

        Storage::put($path, $cdrZip);

        return $path;
    }

    protected function buildQrData(ComprobanteElectronico $c): string
    {
        return implode('|', [
            $c->emisor_ruc,
            $c->tipo_documento,
            $c->serie,
            $c->numero,
            number_format((float) $c->total_igv, 2, '.', ''),
            number_format((float) $c->importe_total, 2, '.', ''),
            Carbon::parse($c->fecha_emision)->format('d/m/Y'),
            $c->receptor_tipo_doc,
            $c->receptor_numero_doc,
        ]);
    }

    /**
     * Convierte un número decimal a letras en español.
     */
    public function numeroALetras(float $numero): string
    {
        $entero = (int) floor($numero);
        $decimales = (int) round(($numero - $entero) * 100);

        $letras = $this->convertirEntero($entero);

        return trim($letras) . ' CON ' . str_pad((string) $decimales, 2, '0', STR_PAD_LEFT) . '/100';
    }

    protected function convertirEntero(int $n): string
    {
        if ($n === 0) {
            return 'CERO';
        }

        if ($n === 1) {
            return 'UN';
        }

        $unidades = ['', 'UN', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE'];
        $decenas = ['DIEZ', 'ONCE', 'DOCE', 'TRECE', 'CATORCE', 'QUINCE', 'DIECISEIS', 'DIECISIETE', 'DIECIOCHO', 'DIECINUEVE'];
        $veintenas = ['VEINTE', 'TREINTA', 'CUARENTA', 'CINCUENTA', 'SESENTA', 'SETENTA', 'OCHENTA', 'NOVENTA'];
        $centenas = ['CIEN', 'DOSCIENTOS', 'TRESCIENTOS', 'CUATROCIENTOS', 'QUINIENTOS', 'SEISCIENTOS', 'SETECIENTOS', 'OCHOCIENTOS', 'NOVECIENTOS'];

        if ($n >= 1000000) {
            $millones = intdiv($n, 1000000);
            $resto = $n % 1000000;
            $prefix = $millones === 1 ? 'UN MILLON' : $this->convertirEntero($millones) . ' MILLONES';

            return trim($prefix . ' ' . ($resto > 0 ? $this->convertirEntero($resto) : ''));
        }

        if ($n >= 1000) {
            $miles = intdiv($n, 1000);
            $resto = $n % 1000;
            $prefix = $miles === 1 ? 'MIL' : $this->convertirEntero($miles) . ' MIL';

            return trim($prefix . ' ' . ($resto > 0 ? $this->convertirEntero($resto) : ''));
        }

        if ($n >= 100) {
            if ($n === 100) {
                return 'CIEN';
            }

            $c = intdiv($n, 100);
            $resto = $n % 100;
            $prefix = $c === 1 ? 'CIENTO' : $centenas[$c - 1];

            return trim($prefix . ' ' . ($resto > 0 ? $this->convertirEntero($resto) : ''));
        }

        if ($n >= 20) {
            $d = intdiv($n, 10);
            $u = $n % 10;

            if ($u === 0) {
                return $veintenas[$d - 2];
            }

            if ($d === 2) {
                return 'VEINTI' . strtolower($unidades[$u]);
            }

            return $veintenas[$d - 2] . ' Y ' . $unidades[$u];
        }

        if ($n >= 10) {
            return $decenas[$n - 10];
        }

        return $unidades[$n];
    }
}