<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreVentaRequest;
use App\Http\Requests\UpdateVentaRequest;
use App\Models\Venta;
use App\Repositories\VentaRepository;
use App\Services\VentaService;
use App\Traits\FilterByAlmacen;
use App\Exports\UniversalExport;
use Barryvdh\DomPDF\Facade\Pdf;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Maatwebsite\Excel\Facades\Excel;

class VentaController extends Controller
{
    use FilterByAlmacen;

    protected VentaService $ventaService;
    protected VentaRepository $ventaRepository;

    public function __construct(VentaService $ventaService, VentaRepository $ventaRepository)
    {
        $this->ventaService = $ventaService;
        $this->ventaRepository = $ventaRepository;

        $this->middleware('permission:ver-venta|crear-venta|mostrar-venta|eliminar-venta', ['only' => ['index', 'show']]);
        $this->middleware('permission:crear-venta', ['only' => ['create', 'store']]);
        $this->middleware('permission:mostrar-venta', ['only' => ['show']]);
        $this->middleware('permission:editar-venta', ['only' => ['edit', 'update']]);
        $this->middleware('permission:eliminar-venta', ['only' => ['destroy']]);
    }

    public function index(Request $request)
    {
        $filters = $request->only([
            'busqueda', 'metodo_pago', 'date_from', 'date_to',
            'per_page', 'sort', 'direction', 'estado_pago',
            'user_id', 'cliente_id'
        ]);

        $ventas = $this->ventaRepository->getVentasIndex($filters);
        $stats = $this->ventaRepository->getVentasStats($filters);
        $filterData = $this->ventaRepository->getIndexFilterData();

        // Extraer variables individuales de filtros para la vista
        $busqueda   = $filters['busqueda'] ?? null;
        $metodoPago = $filters['metodo_pago'] ?? null;
        $estadoPago = $filters['estado_pago'] ?? null;
        $dateFrom   = $filters['date_from'] ?? null;
        $dateTo     = $filters['date_to'] ?? null;
        $perPage    = $filters['per_page'] ?? 10;
        $sort       = $filters['sort'] ?? 'fecha_hora';
        $direction  = $filters['direction'] ?? 'desc';
        $userId     = $filters['user_id'] ?? null;
        $clienteId  = $filters['cliente_id'] ?? null;

        // Extraer stats manteniendo nombres originales para la vista
        $totalVentasMonto      = $stats['totalVentasMonto'];
        $ventasPagadas         = $stats['ventasPagadas'];
        $ventasPendientesPago  = $stats['ventasPendientesPago'];

        // Datos para dropdowns de filtros
        $usuarios      = $filterData['usuarios'];
        $clientesIndex = $filterData['clientesIndex'];

        return view('admin.venta.index', compact(
            'ventas',
            'busqueda',
            'metodoPago',
            'estadoPago',
            'dateFrom',
            'dateTo',
            'perPage',
            'sort',
            'direction',
            'totalVentasMonto',
            'ventasPagadas',
            'ventasPendientesPago',
            'userId',
            'clienteId',
            'usuarios',
            'clientesIndex'
        ));
    }

    public function create()
    {
        $formData = $this->ventaRepository->getCreateFormData();
        return view('admin.venta.create', $formData);
    }

    public function store(StoreVentaRequest $request)
    {
        try {
            if (!$this->canAccessAlmacen($request->almacen_id)) {
                return redirect()->back()->withInput()->with('error', 'No tiene permiso para realizar ventas en este almacén.');
            }

            $data = $request->validated();
            if (empty($data['numero_comprobante'])) {
                $data['numero_comprobante'] = $this->ventaRepository->getNextComprobanteNumber();
            }

            $this->ventaService->crearVenta($data, auth()->id());

            return redirect()->route('ventas.index')
                ->with('success', 'Venta registrada exitosamente');
        } catch (Exception $e) {
            return redirect()->back()
                ->withInput()
                ->with('error', 'Error al registrar la venta: ' . $e->getMessage());
        }
    }

    public function show(Venta $venta)
    {
        if (!$this->canAccessAlmacen($venta->almacen_id)) {
            if (request()->ajax() || request()->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Acceso denegado'], 403);
            }
            return redirect()->route('ventas.index')->with('error', 'No tiene acceso a esta venta.');
        }

        $this->ventaRepository->loadVentaRelaciones($venta);

        if (request()->ajax() || request()->wantsJson()) {
            $telefono = optional(optional($venta->cliente)->persona)->telefono;
            $pdfUrl = route('ventas.pdf', ['id' => $venta->id]);
            $facturaUrl = URL::temporarySignedRoute(
                'facturas.ventas',
                now()->addDays(30),
                ['venta' => $venta->id]
            );

            return response()->json([
                'success'     => true,
                'venta'       => $venta,
                'telefono'    => $telefono,
                'pdf_url'     => $pdfUrl,
                'factura_url' => $facturaUrl,
                'edit_url'    => auth()->user()->can('editar-venta')
                    ? route('ventas.edit', $venta->id)
                    : null,
                'html' => view('admin.venta.show-modal', compact('venta'))->render()
            ]);
        }

        return view('admin.venta.show', compact('venta'));
    }

    public function edit(string $id)
    {
        $formData = $this->ventaRepository->getEditFormData($id);

        if (!$this->canAccessAlmacen($formData['venta']->almacen_id)) {
            return redirect()->route('ventas.index')->with('error', 'No tiene acceso a esta venta.');
        }

        return view('admin.venta.edit', $formData);
    }

    public function update(UpdateVentaRequest $request, string $id)
    {
        try {
            $venta = Venta::findOrFail($id);

            if (!$this->canAccessAlmacen($venta->almacen_id) || !$this->canAccessAlmacen($request->almacen_id)) {
                return redirect()->back()->withInput()->with('error', 'Acceso denegado al almacen.');
            }

            $this->ventaService->actualizarVenta($venta, $request->validated());

            return redirect()->route('ventas.index')
                ->with('success', 'Venta actualizada exitosamente');
        } catch (Exception $e) {
            return redirect()->back()
                ->withInput()
                ->with('error', 'Error al actualizar la venta: ' . $e->getMessage());
        }
    }

    public function destroy(string $id)
    {
        try {
            $venta = $this->ventaRepository->getVentaParaEliminar($id);

            if (!$this->canAccessAlmacen($venta->almacen_id)) {
                return redirect()->route('ventas.index')->with('error', 'No tiene acceso para eliminar esta venta.');
            }

            $this->ventaService->eliminarVenta($venta);

            return redirect()->route('ventas.index')
                ->with('success', 'Venta eliminada y stock revertido correctamente');
        } catch (Exception $e) {
            return redirect()->route('ventas.index')
                ->with('error', 'No se pudo eliminar la venta: ' . $e->getMessage());
        }
    }

    public function checkStock(Request $request)
    {
        $request->validate([
            'producto_id' => 'required|exists:productos,id',
            'almacen_id'  => 'required|exists:almacenes,id',
        ]);

        if (!$this->canAccessAlmacen($request->almacen_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Acceso denegado a este almacén.',
            ], 403);
        }

        $result = $this->ventaService->checkStock($request->producto_id, $request->almacen_id);
        return response()->json($result);
    }

    public function actualizarEstadoPago(Request $request, string $id)
    {
        try {
            $venta = Venta::with('pagos')->findOrFail($id);

            if (!$this->canAccessAlmacen($venta->almacen_id)) {
                return response()->json(['success' => false, 'message' => 'Acceso denegado'], 403);
            }

            $venta = $this->ventaService->actualizarEstadoPago($venta, $request->all());

            return response()->json([
                'success' => true,
                'message' => 'Estado de pago actualizado correctamente',
                'venta'   => $venta,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar el estado de pago: ' . $e->getMessage(),
            ], 400);
        }
    }

    public function actualizarEstadoEntrega(Request $request, string $id)
    {
        try {
            $venta = Venta::findOrFail($id);
            $estado = $request->input('estado_entrega', 'entregado');

            $venta = $this->ventaService->actualizarEstadoEntrega($venta, $estado);

            return response()->json([
                'success' => true,
                'message' => 'Estado de entrega actualizado correctamente',
                'venta'   => $venta,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar el estado de entrega: ' . $e->getMessage(),
            ], 400);
        }
    }

    // ─── PDF y Reportes ────────────────────────────────────────────────

    public function generarPdf($id, Request $request)
    {
        $venta = $this->ventaRepository->getVentaParaPdf($id);

        $pdf = Pdf::loadview('admin.venta.pdf', compact('venta'))
            ->setPaper('a4', 'portrait');

        $fileName = "VENTA-{$venta->numero_comprobante}-{$venta->cliente->persona->razon_social}.pdf";

        if ($request->has('print')) {
            return $pdf->stream($fileName);
        }

        return $pdf->download($fileName);
    }

    public function facturaPublica(Venta $venta, Request $request)
    {
        $venta->load([
            'comprobante',
            'cliente.persona.documento',
            'user',
            'detalles.producto',
            'almacen'
        ]);

        $pdf = Pdf::loadview('admin.venta.pdf', compact('venta'))
            ->setPaper('a4', 'portrait');

        $fileName = "VENTA-{$venta->numero_comprobante}.pdf";

        if ($request->boolean('download')) {
            return $pdf->download($fileName);
        }

        return $pdf->stream($fileName);
    }

    public function reporteCaja(Request $request)
    {
        $filters = $request->only([
            'date_from', 'date_to', 'almacen_id', 'user_id',
            'metodo_pago', 'estado_pago', 'estado_entrega', 'saldo_filtro'
        ]);

        $data = $this->ventaRepository->getReporteCajaData($filters);
        return view('admin.venta.reporte-caja', $data);
    }

    public function exportReporteCajaExcel(Request $request)
    {
        $filters = $request->only([
            'date_from', 'date_to', 'almacen_id', 'user_id',
            'metodo_pago', 'estado_pago', 'estado_entrega', 'saldo_filtro'
        ]);

        $data = $this->ventaRepository->getReporteCajaData($filters);
        $collection = collect($data['report']);

        $headings = ['Sucursal', 'Usuario', 'Debe recoger (Efectivo)', 'Efectivo', 'QR', 'Debito', 'Deposito', 'Otro', 'Total'];
        $mapping = [
            'almacen',
            'usuario',
            fn($r) => number_format((float)($r['debe_recoger_caja'] ?? 0), 2, '.', ''),
            fn($r) => number_format((float)($r['efectivo'] ?? 0), 2, '.', ''),
            fn($r) => number_format((float)($r['qr'] ?? 0), 2, '.', ''),
            fn($r) => number_format((float)($r['debito'] ?? 0), 2, '.', ''),
            fn($r) => number_format((float)($r['deposito'] ?? 0), 2, '.', ''),
            fn($r) => number_format((float)($r['otro'] ?? 0), 2, '.', ''),
            fn($r) => number_format((float)($r['total'] ?? 0), 2, '.', ''),
        ];

        return Excel::download(
            new UniversalExport($collection, $headings, $mapping, 'venta', 'Reporte de Caja'),
            'reporte_caja_' . now()->format('Y-m-d_H-i-s') . '.xlsx'
        );
    }

    public function exportReporteCajaPdf(Request $request)
    {
        $filters = $request->only([
            'date_from', 'date_to', 'almacen_id', 'user_id',
            'metodo_pago', 'estado_pago', 'estado_entrega', 'saldo_filtro'
        ]);

        $data = $this->ventaRepository->getReporteCajaData($filters);

        $headings = ['Sucursal', 'Usuario', 'Debe recoger (Efectivo)', 'Efectivo', 'QR', 'Debito', 'Deposito', 'Otro', 'Total'];
        $rows = collect($data['report'])->map(function ($r) {
            return [
                $r['almacen'] ?? 'N/A',
                $r['usuario'] ?? 'N/A',
                number_format((float)($r['debe_recoger_caja'] ?? 0), 2),
                number_format((float)($r['efectivo'] ?? 0), 2),
                number_format((float)($r['qr'] ?? 0), 2),
                number_format((float)($r['debito'] ?? 0), 2),
                number_format((float)($r['deposito'] ?? 0), 2),
                number_format((float)($r['otro'] ?? 0), 2),
                number_format((float)($r['total'] ?? 0), 2),
            ];
        });

        $pdf = Pdf::loadview('admin.exports.universal_pdf', [
            'title'    => 'Reporte de Caja',
            'headings' => $headings,
            'rows'     => $rows,
            'count'    => $rows->count(),
            'date'     => now()->format('d/m/Y H:i'),
        ])->setPaper('a4', 'landscape');

        return $pdf->download('reporte_caja_' . now()->format('Y-m-d_H-i-s') . '.pdf');
    }
}
