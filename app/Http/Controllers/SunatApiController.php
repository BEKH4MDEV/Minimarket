<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Helpers\SunatValidator;
use App\Helpers\UbigeoPeru;

class SunatApiController extends Controller
{
    /** Buscar ubigeos para autocomplete */
    public function buscarUbigeo(Request $request)
    {
        $q = $request->get('q', '');
        if (strlen($q) < 2) return response()->json([]);
        return response()->json(UbigeoPeru::search($q));
    }

    /** Validar RUC o DNI */
    public function validarDocumento(Request $request)
    {
        $doc = preg_replace('/\D/', '', (string) $request->documento);
        $tipo = SunatValidator::detectTipo($doc);

        $valido = match($tipo) {
            'RUC' => SunatValidator::isValidRuc($doc),
            'DNI' => SunatValidator::isValidDni($doc),
            default => false,
        };

        return response()->json([
            'valido' => $valido,
            'tipo' => $tipo,
            'codigo_sunat' => SunatValidator::codigoSunat($tipo),
            'documento' => $doc,
        ]);
    }
}
