<?php

namespace App\Repositories;

use App\Models\Almacen;
use App\Models\Cliente;
use App\Models\Comprobante;
use App\Models\Documento;
use App\Models\GrupoCliente;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Traits\FilterByAlmacen;
use Illuminate\Http\Request;

class VentaRepository
{
    use FilterByAlmacen;

    /**
     * Obtener ventas paginadas con filtros, búsqueda y ordenamiento.
     *
     * @param array $filters Filtros del request (busqueda, metodo_pago, date_from, date_to, per_page, sort, direction, estado_pago)
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator
     */
    public function getVentasIndex(array $filters)
    {
        $busqueda   = $filters['busqueda'] ?? null;
        $metodoPago = $filters['metodo_pago'] ?? null;
        $dateFrom   = $filters['date_from'] ?? null;
        $dateTo     = $filters['date_to'] ?? null;
        $perPage    = $filters['per_page'] ?? 10;
        $sort       = $filters['sort'] ?? 'fecha_hora';
        $direction  = $filters['direction'] ?? 'desc';
        $estadoPago = $filters['estado_pago'] ?? null;
        $userId     = $filters['user_id'] ?? null;
        $clienteId  = $filters['cliente_id'] ?? null;

        // Validar per_page y direction
        $perPageValue = $perPage === 'all' ? 1000000 : (in_array((int)$perPage, [5, 10, 15, 20, 25]) ? (int)$perPage : 10);
        if (!in_array($direction, ['asc', 'desc'])) $direction = 'desc';

        $query = Venta::with(['comprobante', 'cliente.persona', 'user', 'pagos'])
            ->where('estado', 1);

        // Filtrar por almacén del usuario
        $query = $this->filterByUserAlmacen($query);

        // Búsqueda general
        if ($busqueda) {
            $query->where(function ($q) use ($busqueda) {
                $q->where('numero_comprobante', 'like', "%{$busqueda}%")
                    ->orWhereHas('cliente.persona', function ($pq) use ($busqueda) {
                        $pq->where('razon_social', 'like', "%{$busqueda}%")
                            ->orWhere('numero_documento', 'like', "%{$busqueda}%");
                    })
                    ->orWhereHas('comprobante', function ($cq) use ($busqueda) {
                        $cq->where('tipo_comprobante', 'like', "%{$busqueda}%");
                    });
            });
        }

        // Filtro por método de pago
        if ($metodoPago) {
            $query->whereHas('pagos', function ($q) use ($metodoPago) {
                $q->where('metodo_pago', $metodoPago);
            });
        }

        // Filtro por estado de pago
        $this->applyEstadoPagoFilter($query, $estadoPago);

        // Filtro por vendedor/usuario
        if ($userId) {
            $query->where('user_id', $userId);
        }

        // Filtro por cliente
        if ($clienteId) {
            $query->where('cliente_id', $clienteId);
        }

        // Filtro por rango de fechas
        if ($dateFrom) {
            $query->whereDate('fecha_hora', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('fecha_hora', '<=', $dateTo);
        }

        // Ordenamiento
        $this->applySorting($query, $sort, $direction);

        return $query->paginate($perPageValue);
    }

    /**
     * Obtener estadísticas de ventas para el footer del index.
     *
     * @param array $filters Mismos filtros del index
     * @return array ['totalVentasMonto', 'ventasPagadas', 'ventasPendientesPago']
     */
    public function getVentasStats(array $filters): array
    {
        $metodoPago = $filters['metodo_pago'] ?? null;
        $dateFrom   = $filters['date_from'] ?? null;
        $dateTo     = $filters['date_to'] ?? null;
        $estadoPago = $filters['estado_pago'] ?? null;
        $userId     = $filters['user_id'] ?? null;
        $clienteId  = $filters['cliente_id'] ?? null;

        $statsQuery = Venta::where('estado', 1);
        $statsQuery = $this->filterByUserAlmacen($statsQuery);

        if ($metodoPago) {
            $statsQuery->whereHas('pagos', function ($q) use ($metodoPago) {
                $q->where('metodo_pago', $metodoPago);
            });
        }

        $this->applyEstadoPagoFilter($statsQuery, $estadoPago);

        if ($userId) $statsQuery->where('user_id', $userId);
        if ($clienteId) $statsQuery->where('cliente_id', $clienteId);
        if ($dateFrom) $statsQuery->whereDate('fecha_hora', '>=', $dateFrom);
        if ($dateTo) $statsQuery->whereDate('fecha_hora', '<=', $dateTo);

        $totalVentasMonto = (clone $statsQuery)->sum('total');

        $ventasPagadas = (clone $statsQuery)
            ->where(function ($q) {
                $q->where('estado_pago', '!=', 'pendiente')
                    ->where('estado_pago', '!=', 0);
            })->count();

        $ventasPendientesPago = (clone $statsQuery)
            ->where(function ($q) {
                $q->where('estado_pago', 'pendiente')
                    ->orWhere('estado_pago', 0);
            })->count();

        return compact('totalVentasMonto', 'ventasPagadas', 'ventasPendientesPago');
    }

    /**
     * Obtener datos para los dropdowns de filtros del index.
     *
     * @return array ['usuarios', 'clientesIndex']
     */
    public function getIndexFilterData(): array
    {
        $userAlmacenId = auth()->user()->almacen_id;

        // Usuarios/vendedores que han realizado ventas
        $usuarios = User::query()
            ->when($userAlmacenId, fn($q) => $q->where('almacen_id', $userAlmacenId))
            ->orderBy('name')
            ->get(['id', 'name']);

        // Clientes con persona activa
        $clientesIndex = Cliente::with(['persona' => function ($query) {
            $query->where('estado', 1);
        }])->get();

        return compact('usuarios', 'clientesIndex');
    }

    /**
     * Obtener el siguiente número de comprobante disponible.
     */
    public function getNextComprobanteNumber(): string
    {
        $lastVenta = Venta::latest()->first();
        $nextNumber = $lastVenta ? (int)$lastVenta->numero_comprobante + 1 : 1;
        return str_pad($nextNumber, 8, '0', STR_PAD_LEFT);
    }

    /**
     * Obtener datos necesarios para el formulario de creación.
     *
     * @return array Con keys: productos, clientes, comprobantes, almacenes, nextComprobanteNumber, documentos, gruposClientes
     */
    public function getCreateFormData(): array
    {
        $productos = Producto::with('tipounidad:id,nombre,maneja_stock')
            ->where('estado', 1)
            ->get(['id', 'codigo', 'nombre', 'precio_compra', 'precio_venta', 'tipounidad_id']);

        $clientes = Cliente::with(['persona' => function ($query) {
            $query->where('estado', 1);
        }, 'grupo'])->get();

        $documentos = Documento::all();

        $gruposClientes = GrupoCliente::where('estado', 1)
            ->orderByRaw("CASE WHEN LOWER(nombre) LIKE '%general%' THEN 0 ELSE 1 END")
            ->orderBy('nombre')
            ->get();

        $comprobantes = Comprobante::all();
        $almacenes = $this->getAlmacenesDisponibles();
        $nextComprobanteNumber = $this->getNextComprobanteNumber();

        return compact(
            'productos',
            'clientes',
            'comprobantes',
            'almacenes',
            'nextComprobanteNumber',
            'documentos',
            'gruposClientes'
        );
    }

    /**
     * Obtener datos necesarios para el formulario de edición.
     *
     * @return array Con keys: venta, productos, clientes, comprobantes, almacenes
     */
    public function getEditFormData(string $id): array
    {
        $venta = Venta::with([
            'comprobante',
            'cliente.persona',
            'detalles.producto.tipounidad',
            'pagos'
        ])->findOrFail($id);

        $comprobantes = Comprobante::all();
        $almacenes = $this->getAlmacenesDisponibles();
        $productos = Producto::where('estado', 1)->get();

        $clientes = Cliente::with(['persona' => function ($query) {
            $query->where('estado', 1);
        }, 'grupo'])->get();

        return compact('venta', 'productos', 'clientes', 'comprobantes', 'almacenes');
    }

    /**
     * Cargar relaciones completas de una venta para la vista show.
     */
    public function loadVentaRelaciones(Venta $venta): Venta
    {
        $venta->load([
            'comprobante',
            'cliente.persona',
            'user',
            'detalles.producto.tipounidad',
            'almacen',
            'pagos'
        ]);

        return $venta;
    }

    /**
     * Obtener venta con relaciones para generar PDF.
     */
    public function getVentaParaPdf(int $id): Venta
    {
        return Venta::with([
            'comprobante',
            'cliente.persona.documento',
            'user',
            'detalles.producto',
            'almacen'
        ])->findOrFail($id);
    }

    /**
     * Obtener venta con detalles para eliminar (revertir stock).
     */
    public function getVentaParaEliminar(string $id): Venta
    {
        return Venta::with('detalles.producto.tipounidad')->findOrFail($id);
    }

    /**
     * Obtener datos completos para el reporte de caja.
     *
     * @param array $filters Filtros del request
     * @return array Datos para la vista del reporte
     */
    public function getReporteCajaData(array $filters): array
    {
        $dateFrom       = $filters['date_from'] ?? now()->toDateString();
        $dateTo         = $filters['date_to'] ?? now()->toDateString();
        $userAlmacenId  = auth()->user()->almacen_id;
        $almacenId      = $userAlmacenId ?: ($filters['almacen_id'] ?? null);
        $userId         = $filters['user_id'] ?? null;
        $metodo         = $filters['metodo_pago'] ?? null;
        $estadoPago     = $filters['estado_pago'] ?? null;
        $estadoEntrega  = $filters['estado_entrega'] ?? null;
        $saldoFiltro    = $filters['saldo_filtro'] ?? null;

        $almacenes = $userAlmacenId
            ? Almacen::where('id', $userAlmacenId)->get(['id', 'nombre'])
            : Almacen::where('estado', 1)->orderBy('nombre')->get(['id', 'nombre']);

        $usuarios = User::query()
            ->when($userAlmacenId, fn($q) => $q->where('almacen_id', $userAlmacenId))
            ->orderBy('name')
            ->get(['id', 'name']);

        $report = $this->buildReportePagos($dateFrom, $dateTo, $almacenId, $userId, $metodo, $estadoPago, $estadoEntrega, $saldoFiltro);
        $totales = $this->calcularTotalesReporte($report);
        $kpis = $this->calcularKpisReporte($report, $totales, $dateFrom, $dateTo, $almacenId, $userId, $metodo, $estadoPago, $estadoEntrega, $saldoFiltro);

        return [
            'report'        => $report,
            'totales'       => $totales,
            'dateFrom'      => $dateFrom,
            'dateTo'        => $dateTo,
            'almacenId'     => $almacenId,
            'userId'        => $userId,
            'metodoPago'    => $metodo,
            'estadoPago'    => $estadoPago,
            'estadoEntrega' => $estadoEntrega,
            'saldoFiltro'   => $saldoFiltro,
            'almacenes'     => $almacenes,
            'usuarios'      => $usuarios,
            'kpis'          => $kpis,
        ];
    }

    /**
     * Obtener almacenes disponibles según el usuario autenticado.
     */
    public function getAlmacenesDisponibles()
    {
        $userAlmacenId = auth()->user()->almacen_id;

        if ($userAlmacenId) {
            return Almacen::where('estado', 1)->where('id', $userAlmacenId)->get();
        }

        return Almacen::where('estado', 1)->get();
    }

    // ─── Métodos privados ──────────────────────────────────────────────

    /**
     * Aplicar filtro de estado de pago a un query.
     */
    private function applyEstadoPagoFilter($query, ?string $estadoPago): void
    {
        if (!$estadoPago) return;

        if ($estadoPago === 'con_saldo') {
            $query->where(function ($q) {
                $q->where('estado_pago', 'pendiente')
                  ->orWhere('estado_pago', 'parcial')
                  ->orWhere('estado_pago', '0')
                  ->orWhereRaw('COALESCE(total,0) > COALESCE(monto_pagado,0)');
            });
        } else {
            $query->where('estado_pago', $estadoPago);
        }
    }

    /**
     * Aplicar ordenamiento al query de ventas.
     */
    private function applySorting($query, string $sort, string $direction): void
    {
        switch ($sort) {
            case 'cliente':
                $query->join('clientes', 'ventas.cliente_id', '=', 'clientes.id')
                    ->join('personas', 'clientes.persona_id', '=', 'personas.id')
                    ->select('ventas.*')
                    ->orderBy('personas.razon_social', $direction);
                break;
            case 'numero_comprobante':
            case 'total':
            case 'fecha_hora':
            case 'estado_pago':
            case 'estado_entrega':
                $query->orderBy($sort, $direction);
                break;
            default:
                $query->latest('fecha_hora');
                break;
        }
    }

    /**
     * Construir datos de pagos agrupados para el reporte de caja.
     */
    private function buildReportePagos(
        string $dateFrom,
        string $dateTo,
        ?string $almacenId,
        ?string $userId,
        ?string $metodo,
        ?string $estadoPago,
        ?string $estadoEntrega,
        ?string $saldoFiltro
    ): array {
        $basePagos = Venta::query()
            ->leftJoin('venta_pagos', 'ventas.id', '=', 'venta_pagos.venta_id')
            ->leftJoin('users', 'ventas.user_id', '=', 'users.id')
            ->leftJoin('almacenes', 'ventas.almacen_id', '=', 'almacenes.id')
            ->where('ventas.estado', 1)
            ->whereNotIn('ventas.estado_pago', ['cancelado', 'anulado'])
            ->whereDate('ventas.fecha_hora', '>=', $dateFrom)
            ->whereDate('ventas.fecha_hora', '<=', $dateTo)
            ->when($almacenId, fn($q) => $q->where('ventas.almacen_id', $almacenId))
            ->when($userId, fn($q) => $q->where('ventas.user_id', $userId))
            ->when($metodo, fn($q) => $q->where('venta_pagos.metodo_pago', $metodo))
            ->when($estadoPago, fn($q) => $q->where('ventas.estado_pago', $estadoPago))
            ->when($estadoEntrega, fn($q) => $q->where('ventas.estado_entrega', $estadoEntrega))
            ->when($saldoFiltro === 'con_saldo', fn($q) => $q->whereRaw('COALESCE(ventas.total,0) > COALESCE(ventas.monto_pagado,0)'))
            ->when($saldoFiltro === 'sin_saldo', fn($q) => $q->whereRaw('COALESCE(ventas.total,0) <= COALESCE(ventas.monto_pagado,0)'));

        $rows = $basePagos->selectRaw("
                ventas.almacen_id,
                COALESCE(almacenes.nombre, '(Sin sucursal)') as almacen,
                ventas.user_id,
                COALESCE(users.name,'(Sin usuario)') as usuario,
                venta_pagos.metodo_pago,
                SUM(venta_pagos.monto) as monto
            ")
            ->groupBy('ventas.almacen_id', 'almacenes.nombre', 'ventas.user_id', 'users.name', 'venta_pagos.metodo_pago')
            ->orderBy('almacen')
            ->orderBy('usuario')
            ->get();

        $report = [];
        foreach ($rows as $r) {
            $key = ($r->almacen_id ?? 0) . '-' . ($r->user_id ?? 0);
            if (!isset($report[$key])) {
                $report[$key] = [
                    'almacen_id' => $r->almacen_id,
                    'almacen'    => $r->almacen,
                    'user_id'    => $r->user_id,
                    'usuario'    => $r->usuario,
                    'efectivo'   => 0.0,
                    'qr'         => 0.0,
                    'debito'     => 0.0,
                    'deposito'   => 0.0,
                    'otro'       => 0.0,
                ];
            }
            $metodoPago = $r->metodo_pago;
            if (isset($report[$key][$metodoPago])) {
                $report[$key][$metodoPago] += (float)$r->monto;
            }
        }

        return array_values(array_map(function ($row) {
            $row['total'] = $row['efectivo'] + $row['qr'] + $row['debito'] + $row['deposito'] + $row['otro'];
            $row['debe_recoger_caja'] = $row['efectivo'];
            return $row;
        }, $report));
    }

    /**
     * Calcular totales del reporte de caja.
     */
    private function calcularTotalesReporte(array $report): array
    {
        $totales = [
            'efectivo' => array_sum(array_column($report, 'efectivo')),
            'qr'       => array_sum(array_column($report, 'qr')),
            'debito'   => array_sum(array_column($report, 'debito')),
            'deposito' => array_sum(array_column($report, 'deposito')),
            'otro'     => array_sum(array_column($report, 'otro')),
        ];
        $totales['total'] = $totales['efectivo'] + $totales['qr'] + $totales['debito'] + $totales['deposito'] + $totales['otro'];
        $totales['debe_recoger_caja'] = $totales['efectivo'];

        return $totales;
    }

    /**
     * Calcular KPIs para el reporte de caja.
     */
    private function calcularKpisReporte(
        array $report,
        array $totales,
        string $dateFrom,
        string $dateTo,
        ?string $almacenId,
        ?string $userId,
        ?string $metodo,
        ?string $estadoPago,
        ?string $estadoEntrega,
        ?string $saldoFiltro
    ): array {
        $ventasQuery = Venta::query()
            ->where('estado', 1)
            ->whereNotIn('estado_pago', ['cancelado', 'anulado'])
            ->whereDate('fecha_hora', '>=', $dateFrom)
            ->whereDate('fecha_hora', '<=', $dateTo)
            ->when($almacenId, fn($q) => $q->where('almacen_id', $almacenId))
            ->when($userId, fn($q) => $q->where('user_id', $userId))
            ->when($estadoPago, fn($q) => $q->where('estado_pago', $estadoPago))
            ->when($estadoEntrega, fn($q) => $q->where('estado_entrega', $estadoEntrega))
            ->when($metodo, fn($q) => $q->whereHas('pagos', fn($p) => $p->where('metodo_pago', $metodo)))
            ->when($saldoFiltro === 'con_saldo', fn($q) => $q->whereRaw('COALESCE(total,0) > COALESCE(monto_pagado,0)'))
            ->when($saldoFiltro === 'sin_saldo', fn($q) => $q->whereRaw('COALESCE(total,0) <= COALESCE(monto_pagado,0)'));

        $saldoPendienteTotal = (clone $ventasQuery)
            ->selectRaw('SUM(CASE WHEN COALESCE(total,0) > COALESCE(monto_pagado,0) THEN COALESCE(total,0) - COALESCE(monto_pagado,0) ELSE 0 END) as saldo')
            ->value('saldo') ?? 0;

        $ventasConSaldo = (clone $ventasQuery)
            ->whereRaw('COALESCE(total,0) > COALESCE(monto_pagado,0)')
            ->count();

        return [
            'ventas_count'          => (clone $ventasQuery)->count(),
            'usuarios_count'        => count(array_unique(array_column($report, 'user_id'))),
            'cobrado_total'         => (float)$totales['total'],
            'debe_caja'             => (float)$totales['debe_recoger_caja'],
            'saldo_pendiente_total' => (float)($saldoPendienteTotal ?? 0),
            'ventas_con_saldo'      => (int)$ventasConSaldo,
        ];
    }
}
