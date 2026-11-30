<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\AppBaseController;
use App\Http\Resources\PostulacionDetalleResource;
use App\Models\Candidato;
use App\Models\Postulacion;
use App\Models\Vacante;
use Illuminate\Support\Str;
use App\Models\PostulacionEstado;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class PostulacionApiController extends AppBaseController implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('abilities:ver postulaciones', only: ['index', 'show', 'cv', 'contacto', 'listarArchivos', 'descargarArchivo']),
            new Middleware('abilities:crear postulaciones', only: ['store']),
            new Middleware('abilities:historial postulaciones', only: ['historial']),
            new Middleware('abilities:editar postulaciones', only: ['update', 'comentar', 'subirArchivo', 'eliminarArchivo']),
            new Middleware('abilities:asignar postulaciones', only: ['asignar']),
        ];
    }

    /**
     * GET|HEAD /reclutamiento/postulaciones
     */
    public function index(Request $request): JsonResponse
    {
        return $this->executeOperation(function () use ($request) {
            $consulta = Postulacion::query()
                ->visiblesPara($request->user())
                ->whereNotIn('estado_id', [
                    PostulacionEstado::CONTRATADO,
                    PostulacionEstado::RECHAZO_OFERTA,
                ])
                ->with(['vacante', 'candidato', 'estado.bandeja', 'asignacion']);

            $postulaciones = QueryBuilder::for($consulta, $request)
                ->allowedFilters(
                    AllowedFilter::exact('id'),
                    AllowedFilter::exact('vacante_id'),
                    AllowedFilter::exact('candidato_id'),
                    AllowedFilter::exact('estado_id'),
                    AllowedFilter::exact('fuente_reclutamiento'),
                    AllowedFilter::scope('bandeja', 'enBandeja'),
                    AllowedFilter::callback('asignadas_a_mi', fn ($q) => $q->whereHas(
                        'asignacion',
                        fn ($a) => $a->where('users_id', $request->user()->id)
                    )),
                    AllowedFilter::callback('fecha_desde', fn ($q, $valor) => $q->whereDate('fecha_postulacion', '>=', $valor)),
                    AllowedFilter::callback('fecha_hasta', fn ($q, $valor) => $q->whereDate('fecha_postulacion', '<=', $valor)),
                )
                ->allowedSorts('id', 'vacante_id', 'estado_id', 'fecha_postulacion', 'created_at')
                ->allowedIncludes('vacante', 'candidato', 'estado', 'seguimientos', 'asignacion')
                ->defaultSort('-id')
                ->jsonPaginate($request->input('page.size') ?? 10);

            return $this->sendResponse(
                $postulaciones->toArray(),
                'Postulaciones recuperadas con éxito.'
            );
        });
    }

    public function historial(Request $request): JsonResponse
    {
        return $this->executeOperation(function () use ($request) {
            $consulta = Postulacion::query()->with([
                'candidato:id,primer_nombre,segundo_nombre,tercer_nombre,primer_apellido,segundo_apellido,correo_contacto',
                'vacante:id,nombre',
                'estado:id,nombre,codigo',
                'seguimientos' => fn ($q) => $q->orderBy('fecha_cambio')->orderBy('id'),
                'seguimientos.estadoActual:id,nombre,codigo',
                'seguimientos.user',
            ]);

            $postulaciones = QueryBuilder::for($consulta, $request)
                ->allowedFilters(
                    AllowedFilter::exact('vacante_id'),
                    AllowedFilter::exact('candidato_id'),
                    AllowedFilter::exact('estado_id'),
                    AllowedFilter::callback('buscar', fn ($q, $valor) => $q->whereHas(
                        'candidato',
                        fn ($c) => $c->where('dpi', 'like', "%{$valor}%")
                            ->orWhere('primer_nombre', 'like', "%{$valor}%")
                            ->orWhere('primer_apellido', 'like', "%{$valor}%")
                            ->orWhere('correo_contacto', 'like', "%{$valor}%")
                    )),
                    AllowedFilter::callback('fecha_desde', fn ($q, $valor) => $q->whereDate('fecha_postulacion', '>=', $valor)),
                    AllowedFilter::callback('fecha_hasta', fn ($q, $valor) => $q->whereDate('fecha_postulacion', '<=', $valor)),
                )
                ->allowedSorts('id', 'fecha_postulacion', 'estado_id')
                ->defaultSort('-id')
                ->jsonPaginate($request->input('page.size') ?? 10)
                ->through(fn (Postulacion $p) => [
                    'id' => $p->id,
                    'candidato_id' => $p->candidato_id,
                    'candidato' => $p->candidato?->nombre_completo,
                    'correo' => $p->candidato?->correo_contacto,
                    'vacante_id' => $p->vacante_id,
                    'vacante' => $p->vacante?->nombre,
                    'estado' => $p->estado?->nombre,
                    'estado_codigo' => $p->estado?->codigo,
                    'fecha_postulacion' => $p->fecha_postulacion?->toDateString(),
                    'porcentaje' => $p->seguimientos->last()?->porcentaje ?? 0,
                    'seguimiento' => $p->seguimientos->map(fn ($s) => [
                        'estado' => $s->estadoActual?->nombre,
                        'estado_codigo' => $s->estadoActual?->codigo,
                        'porcentaje' => $s->porcentaje,
                        'comentario' => $s->comentario,
                        'usuario' => $s->user?->nombre_completo,
                        'fecha' => $s->fecha_cambio?->toIso8601String(),
                    ])->values(),
                ]);

            return $this->sendResponse($postulaciones->toArray(), 'Historial de postulaciones recuperado con éxito.');
        });
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'vacante_id' => ['required', 'integer', 'min:1'],
            'candidato_id' => ['required', 'integer', 'min:1'],
            'fuente_reclutamiento' => ['nullable', Rule::in(['linkedin', 'referido', 'portal_empleo', 'otro'])],
        ]);

        return $this->executeTransaction(function () use ($datos) {
            $vacante = Vacante::query()->publicas()->find($datos['vacante_id']);

            if (! $vacante) {
                return response()->json(['message' => 'La vacante no está disponible.'], 422);
            }

            $candidato = Candidato::find($datos['candidato_id']);

            if (! $candidato) {
                return response()->json(['message' => 'El candidato no existe.'], 422);
            }

            $faltantes = $candidato->faltantesParaPostular();

            if ($faltantes !== []) {
                return response()->json([
                    'message' => 'El perfil del candidato está incompleto. Falta: '.implode(', ', $faltantes).'.',
                    'faltantes' => $faltantes,
                ], 422);
            }

            $yaPostulado = Postulacion::where('vacante_id', $vacante->id)
                ->where('candidato_id', $datos['candidato_id'])
                ->exists();

            if ($yaPostulado) {
                return response()->json(['message' => 'El candidato ya está postulado a esta vacante.'], 409);
            }

            $postulacion = Postulacion::create([
                'vacante_id' => $vacante->id,
                'candidato_id' => $datos['candidato_id'],
                'estado_id' => Postulacion::ESTADO_INICIAL,
                'fecha_postulacion' => now()->toDateString(),
                'fuente_reclutamiento' => $datos['fuente_reclutamiento'] ?? 'otro',
            ]);

            if ($vacante->user_encargado) {
                $postulacion->asignacion()->create([
                    'users_id' => $vacante->user_encargado,
                    'bandeja_id' => $postulacion->estado()->value('bandeja_id'),
                    'estado_id' => $postulacion->estado_id,
                    'nombre' => Str::limit($vacante->encargado?->nombre_completo ?? '', 45, ''),
                ]);
            }

            $postulacion->registrarSeguimiento(Postulacion::ESTADO_INICIAL, null, 'Postulación creada desde el sistema', null, 0);

            return $this->sendResponse(['id' => $postulacion->id], 'Postulación creada con éxito.');
        });
    }

    /**
     * GET|HEAD /reclutamiento/postulaciones/{postulacion}
     */
    public function show(Request $request, Postulacion $postulacion): JsonResponse
    {
        return $this->executeOperation(function () use ($request, $postulacion) {
            $detalle = Postulacion::query()
                ->visiblesPara($request->user())
                ->with([
                    'vacante.puesto',
                    'vacante.sede',
                    'vacante.requisitos',
                    'candidato.conocimientos',
                    'candidato.experiencias',
                    'candidato.formaciones',
                    'estado',
                ])
                ->findOrFail($postulacion->getKey());

            $cv = $detalle->candidato?->cvActual();

            $datos = (new PostulacionDetalleResource($detalle))->resolve();

            $datos['estados_disponibles'] = PostulacionEstado::query()
                ->whereKey($detalle->estadosDisponibles())
                ->get(['id', 'codigo', 'nombre'])
                ->toArray();

            $datos['entrevistas'] = $detalle->entrevistas()
                ->with('estado', 'entrevistador')
                ->orderByDesc('id')
                ->get()
                ->toArray();

            $datos['cv'] = $cv ? [
                'tiene_cv' => true,
                'extension' => pathinfo($cv->file_name, PATHINFO_EXTENSION),
            ] : ['tiene_cv' => false];

            return $this->sendResponse($datos, 'Postulación recuperada con éxito.');
        });
    }
    public function subirArchivo(Request $request, Postulacion $postulacion): JsonResponse
    {
        $validados = $request->validate([
            'coleccion' => ['required', 'string', Rule::in(Postulacion::COLECCIONES_EXAMENES)],
            'archivo' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,doc,docx'],
            'puntuacion' => ['required', 'numeric', 'min:0'],
            'modalidad' => ['required', 'string', 'max:45'],
            'comentarios' => ['nullable', 'string', 'max:255'],
            'entrevistador_id' => ['nullable', 'integer'],
        ], [
            'archivo.mimes' => 'El archivo debe ser PDF, imagen, DOC o DOCX.',
            'archivo.max' => 'El archivo no debe pesar más de 10 MB.',
        ]);

        return $this->executeTransaction(function () use ($request, $postulacion, $validados) {
            $usuario = $request->user();

            $postulacion = Postulacion::query()
                ->visiblesPara($usuario)
                ->findOrFail($postulacion->getKey());

            $evaluacion = $postulacion->evaluaciones()->create([
                'entrevistador_id' => $validados['entrevistador_id'] ?? $usuario->id,
                'puntuacion' => $validados['puntuacion'],
                'modalidad' => $validados['modalidad'],
                'fecha_evaluacion' => now(),
                'comentarios' => $validados['comentarios'] ?? null,
                'users_id' => $usuario->id,
                'postulacion_estado_id' => $postulacion->estado_id,
            ]);

            $postulacion->guardarArchivo($request->file('archivo'), $validados['coleccion'], $usuario, $evaluacion);

            return $this->sendResponse(
                $postulacion->fresh()->archivos($validados['coleccion']),
                'Archivo cargado correctamente.'
            );
        });
    }

    public function listarArchivos(Request $request, Postulacion $postulacion): JsonResponse
    {
        $validados = $request->validate([
            'coleccion' => ['nullable', 'string', Rule::in(Postulacion::COLECCIONES_EXAMENES)],
        ]);

        return $this->executeOperation(function () use ($request, $postulacion, $validados) {
            $postulacion = Postulacion::query()
                ->visiblesPara($request->user())
                ->findOrFail($postulacion->getKey());

            return $this->sendResponse(
                $postulacion->archivos($validados['coleccion'] ?? null),
                'Archivos recuperados con éxito.'
            );
        });
    }

    public function eliminarArchivo(Request $request, Postulacion $postulacion, int $media): JsonResponse
    {
        return $this->executeTransaction(function () use ($request, $postulacion, $media) {
            $postulacion = Postulacion::query()
                ->visiblesPara($request->user())
                ->findOrFail($postulacion->getKey());

            $archivo = $postulacion->media()->findOrFail($media);

            $postulacion->evaluaciones()->whereKey($archivo->getCustomProperty('evaluacion_id'))->delete();
            $archivo->delete();

            return $this->sendResponse([], 'Archivo eliminado correctamente.');
        });
    }

    /**
     * Descarga un archivo de la postulación.
     * GET /reclutamiento/postulaciones/{postulacion}/archivos/{media}
     */
    public function descargarArchivo(Request $request, Postulacion $postulacion, int $media)
    {
        $postulacion = Postulacion::query()
            ->visiblesPara($request->user())
            ->findOrFail($postulacion->getKey());

        return $postulacion->media()->findOrFail($media)->toResponse($request);
    }

    public function contacto(Request $request, Postulacion $postulacion): JsonResponse
    {
        return $this->executeOperation(function () use ($request, $postulacion) {
            $candidato = Postulacion::query()
                ->visiblesPara($request->user())
                ->with('candidato')
                ->findOrFail($postulacion->getKey())
                ->candidato;

            return $this->sendResponse([
                'nombre' => collect([
                    $candidato->primer_nombre,
                    $candidato->segundo_nombre,
                    $candidato->tercer_nombre,
                    $candidato->primer_apellido,
                    $candidato->segundo_apellido,
                ])->filter()->implode(' '),
                'correo' => $candidato->correo_contacto,
                'telefono' => $candidato->telefono_contacto,
            ], 'Contacto del candidato recuperado con éxito.');
        });
    }

    public function cv(Request $request, Postulacion $postulacion)
    {
        $postulacion = Postulacion::query()
            ->visiblesPara($request->user())
            ->with('candidato')
            ->findOrFail($postulacion->getKey());

        $cv = $postulacion->candidato?->cvActual();

        if (! $cv) {
            return response()->json(['message' => 'El candidato no tiene CV cargado.'], 404);
        }

        return $cv->toResponse($request);
    }

    /**
     * Cambia el estado de la postulación y registra el seguimiento.
     * PUT/PATCH /reclutamiento/postulaciones/{postulacion}
     */
    public function update(Request $request, Postulacion $postulacion): JsonResponse
    {
        $validados = $request->validate([
            'estado_id' => ['required', 'integer'],
            'comentario' => ['required', 'string', 'max:255'],
            'puntaje_fase' => ['nullable', 'numeric'],
        ]);

        return $this->executeTransaction(function () use ($request, $postulacion, $validados) {
            $postulacion = Postulacion::query()
                ->visiblesPara($request->user())
                ->findOrFail($postulacion->getKey());

            $postulacion->moverA(
                PostulacionEstado::findOrFail($validados['estado_id']),
                $validados['comentario'],
                $request->user()->id,
                $validados['puntaje_fase'] ?? null
            );

            return $this->sendResponse(
                $postulacion->load('vacante', 'candidato', 'estado', 'seguimientos', 'asignacion')->toArray(),
                'Postulación actualizada con éxito.'
            );
        });
    }

    /**
     * Agrega un comentario a la bitácora de la postulación.
     * POST /reclutamiento/postulaciones/{postulacion}/comentarios
     */
    public function comentar(Request $request, Postulacion $postulacion): JsonResponse
    {
        $validados = $request->validate([
            'comentario' => ['required', 'string', 'max:1000'],
        ]);

        return $this->executeTransaction(function () use ($request, $postulacion, $validados) {
            $postulacion = Postulacion::query()
                ->visiblesPara($request->user())
                ->findOrFail($postulacion->getKey());

            $postulacion->comentar($validados['comentario'], $request->user()->id);

            return $this->sendResponse(
                $postulacion->load('bitacoras')->toArray(),
                'Comentario agregado con éxito.'
            );
        });
    }

    /**
     * Asigna o reasigna la postulación a un reclutador.
     * POST /reclutamiento/postulaciones/{postulacion}/asignar
     */
    public function asignar(Request $request, Postulacion $postulacion): JsonResponse
    {
        $validados = $request->validate([
            'users_id' => ['required', 'integer'],
        ]);

        return $this->executeTransaction(function () use ($request, $postulacion, $validados) {
            $postulacion = Postulacion::query()
                ->visiblesPara($request->user())
                ->findOrFail($postulacion->getKey());

            $postulacion->asignarA($validados['users_id'], $request->user()->id);

            return $this->sendResponse(
                $postulacion->load('vacante', 'candidato', 'estado', 'seguimientos', 'asignacion')->toArray(),
                'Postulación asignada con éxito.'
            );
        });
    }
}
