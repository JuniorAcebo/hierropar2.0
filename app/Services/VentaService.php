<?php

namespace App\Services;

use App\Models\InventarioAlmacen;
use App\Models\Producto;
use App\Models\Venta;
use Exception;
use Illuminate\Support\Facades\DB;

class VentaService
{
    // ─── Stock ─────────────────────────────────────────────────────────

    /**
     * Procesa la salida de stock al confirmar una venta.
     */
    public function procesarSalidaStock(Venta $venta)
    {
        return DB::transaction(function () use ($venta) {
            $almacenId = $venta->almacen_id;

            // Cargar explícitamente para asegurar datos frescos
            $venta->load('detalles.producto.tipounidad');

            foreach ($venta->detalles as $detalle) {
                // Evitar crash si el producto fue eliminado
                if (!$detalle->producto) {
                    continue;
                }

                if ($detalle->producto->tipounidad && !$detalle->producto->tipounidad->maneja_stock) {
                    continue; // No descontar stock si es servicio
                }

                $inventario = InventarioAlmacen::where('producto_id', $detalle->producto_id)
                    ->where('almacen_id', $almacenId)
                    ->lockForUpdate()
                    ->first();

                if (!$inventario || $inventario->stock < $detalle->cantidad) {
                    $nombre = $detalle->producto ? $detalle->producto->nombre : 'Producto eliminado';
                    throw new Exception("Stock insuficiente para el producto: {$nombre}. Disponible: " . ($inventario->stock ?? 0));
                }

                $inventario->stock -= $detalle->cantidad;
                $inventario->save();
            }
        });
    }

    /**
     * Revierte el stock (al eliminar o editar venta).
     */
    public function revertirStock(Venta $venta)
    {
        return DB::transaction(function () use ($venta) {
            $almacenId = $venta->almacen_id;

            // Usar el almacén original de la venta
            $venta->loadMissing('detalles.producto.tipounidad');

            foreach ($venta->detalles as $detalle) {
                if ($detalle->producto->tipounidad && !$detalle->producto->tipounidad->maneja_stock) {
                    continue;
                }

                $inventario = InventarioAlmacen::where('producto_id', $detalle->producto_id)
                    ->where('almacen_id', $almacenId)
                    ->lockForUpdate()
                    ->first();

                if (!$inventario) {
                    InventarioAlmacen::create([
                        'producto_id' => $detalle->producto_id,
                        'almacen_id' => $almacenId,
                        'stock' => $detalle->cantidad
                    ]);
                } else {
                    $inventario->stock += $detalle->cantidad;
                    $inventario->save();
                }
            }
        });
    }

    /**
     * Valida stock antes de crear venta de forma masiva para evitar N+1.
     */
    public function validarStockDisponible($items, $almacenId)
    {
        $productoIds = array_column($items, 'producto_id');
        $productos = Producto::with('tipounidad')->whereIn('id', $productoIds)->get()->keyBy('id');

        foreach ($items as $item) {
            $producto = $productos->get($item['producto_id']);

            if (!$producto) continue;
            if ($producto->tipounidad && !$producto->tipounidad->maneja_stock) continue;

            $inventario = InventarioAlmacen::where('producto_id', $item['producto_id'])
                ->where('almacen_id', $almacenId)
                ->first();

            $stock = $inventario ? $inventario->stock : 0;

            if ($stock < $item['cantidad']) {
                throw new Exception("Stock insuficiente para {$producto->nombre}. Stock actual: {$stock}, Solicitado: {$item['cantidad']}");
            }
        }
    }

    /**
     * Verificar stock disponible de un producto en un almacén específico.
     *
     * @return array ['success' => bool, 'stock' => float, 'ilimitado' => bool]
     */
    public function checkStock(int $productoId, int $almacenId): array
    {
        $producto = Producto::with('tipounidad')->find($productoId);

        // Si el tipo de unidad no maneja stock, retornar como ilimitado
        if ($producto->tipounidad && !$producto->tipounidad->maneja_stock) {
            return [
                'success'   => true,
                'stock'     => 999999,
                'ilimitado' => true,
            ];
        }

        $inventario = InventarioAlmacen::where('producto_id', $productoId)
            ->where('almacen_id', $almacenId)
            ->first();

        return [
            'success' => true,
            'stock'   => (float)($inventario ? $inventario->stock : 0),
        ];
    }

    // ─── Operaciones CRUD ──────────────────────────────────────────────

    /**
     * Centraliza la creación de una venta y sus detalles.
     */
    public function crearVenta(array $data, $userId)
    {
        return DB::transaction(function () use ($data, $userId) {
            // Mapear items para validación de stock
            $itemsParaStock = $this->mapItemsParaStock($data);
            $this->validarStockDisponible($itemsParaStock, $data['almacen_id']);

            $venta = Venta::create([
                'fecha_hora' => $data['fecha_hora'] ?? now(),
                'numero_comprobante' => $data['numero_comprobante'],
                'total' => 0,
                'metodo_pago' => 'efectivo',
                'monto_pagado' => 0,
                'estado_pago' => 'pendiente',
                'estado_entrega' => 'por_entregar',
                'cliente_id' => $data['cliente_id'],
                'almacen_id' => $data['almacen_id'],
                'comprobante_id' => $data['comprobante_id'],
                'user_id' => $userId,
                'nota_personal' => $data['nota_personal'] ?? null,
                'nota_cliente' => $data['nota_cliente'] ?? null,
            ]);

            $total = $this->crearDetallesVenta($venta, $data);
            $this->procesarPagosVenta($venta, $data, $total);
            $this->procesarSalidaStock($venta);

            return $venta;
        });
    }

    /**
     * Centraliza la actualización de una venta.
     */
    public function actualizarVenta(Venta $venta, array $data)
    {
        return DB::transaction(function () use ($venta, $data) {
            // 1. Revertir stock (del almacen original)
            $this->revertirStock($venta);

            // 2. Eliminar detalles viejos
            $venta->detalles()->delete();

            // 3. Update Venta info básica
            $venta->update([
                'numero_comprobante' => $data['numero_comprobante'] ?? $venta->numero_comprobante,
                'fecha_hora' => $data['fecha_hora'] ?? $venta->fecha_hora,
                'cliente_id' => $data['cliente_id'],
                'almacen_id' => $data['almacen_id'],
                'comprobante_id' => $data['comprobante_id'],
                'nota_personal' => $data['nota_personal'] ?? null,
                'nota_cliente' => $data['nota_cliente'] ?? null,
            ]);

            // 4. Validar nuevo stock disponible
            $itemsParaStock = $this->mapItemsParaStock($data);
            $this->validarStockDisponible($itemsParaStock, $data['almacen_id']);

            // 5. Crear nuevos detalles y recalcular total
            $total = $this->crearDetallesVenta($venta, $data);

            // 6. Ajustar pagos y estados
            $venta->pagos()->delete();
            $this->procesarPagosVenta($venta, $data, $total);

            // 7. Salida stock nuevamente
            $venta->refresh();
            $this->procesarSalidaStock($venta);

            return $venta;
        });
    }

    /**
     * Eliminar una venta: revertir stock, borrar detalles y borrar venta.
     */
    public function eliminarVenta(Venta $venta): void
    {
        DB::transaction(function () use ($venta) {
            $this->revertirStock($venta);
            $venta->detalles()->delete();
            $venta->delete();
        });
    }

    // ─── Estado de Pago y Entrega ──────────────────────────────────────

    /**
     * Actualizar el estado de pago de una venta.
     * Maneja lógica de stock según cancelación/recuperación.
     *
     * @return Venta La venta actualizada
     */
    public function actualizarEstadoPago(Venta $venta, array $data): Venta
    {
        return DB::transaction(function () use ($venta, $data) {
            $estadoAnterior = $venta->estado_pago;
            $estadoNuevo = $data['estado_pago'] ?? 'pagado';

            // Manejar stock según cambio de estado
            $this->manejarStockPorCambioEstado($venta, $estadoAnterior, $estadoNuevo);

            // Procesar pagos según el nuevo estado
            $this->procesarCambioPago($venta, $estadoNuevo, $data);

            // Recalcular y actualizar estado final
            $venta->refresh();
            $this->recalcularEstadoPago($venta, $estadoNuevo);

            return $venta;
        });
    }

    /**
     * Actualizar el estado de entrega de una venta.
     */
    public function actualizarEstadoEntrega(Venta $venta, string $estado): Venta
    {
        $venta->update(['estado_entrega' => $estado]);
        return $venta;
    }

    // ─── Métodos privados ──────────────────────────────────────────────

    /**
     * Mapear items del request para validación de stock.
     */
    private function mapItemsParaStock(array $data): array
    {
        $items = [];
        foreach ($data['arrayidproducto'] as $index => $productoId) {
            if (empty($productoId)) continue;
            $items[] = [
                'producto_id' => $productoId,
                'cantidad'    => $data['arraycantidad'][$index],
            ];
        }
        return $items;
    }

    /**
     * Crear los detalles de una venta y retornar el total calculado.
     */
    private function crearDetallesVenta(Venta $venta, array $data): float
    {
        $total = 0;
        foreach ($data['arrayidproducto'] as $index => $productoId) {
            $cantidad    = floatval($data['arraycantidad'][$index] ?? 0);
            $precioVenta = floatval($data['arrayprecioventa'][$index] ?? 0);
            $descuento   = floatval($data['arraydescuento'][$index] ?? 0);

            if (empty($productoId) || $cantidad <= 0 || $precioVenta <= 0) {
                continue;
            }

            $venta->detalles()->create([
                'producto_id'  => $productoId,
                'cantidad'     => $cantidad,
                'precio_venta' => $precioVenta,
                'descuento'    => $descuento,
            ]);

            $total += ($cantidad * $precioVenta) - $descuento;
        }

        return $total;
    }

    /**
     * Procesar pagos de una venta y actualizar montos/estados.
     */
    private function procesarPagosVenta(Venta $venta, array $data, float $total): void
    {
        $payments = $this->normalizePayments($data, $total);
        if (!empty($payments)) {
            $venta->pagos()->createMany($payments);
        }

        $montoPagado = (float) $venta->pagos()->sum('monto');
        $estadoPago  = $this->calcularEstadoPago($montoPagado, $total);
        $metodoPago  = $this->calcularMetodoPago($venta);

        $venta->update([
            'total'        => $total,
            'monto_pagado' => $montoPagado,
            'estado_pago'  => $estadoPago,
            'metodo_pago'  => $metodoPago,
        ]);
    }

    /**
     * Manejar stock según cambio de estado de pago (cancelar/recuperar).
     */
    private function manejarStockPorCambioEstado(Venta $venta, string $estadoAnterior, string $estadoNuevo): void
    {
        $estadosCancelados = ['cancelado', 'anulado'];

        // Si se cancela/anula y no estaba cancelada antes → Revertir stock
        if (in_array($estadoNuevo, $estadosCancelados) && !in_array($estadoAnterior, $estadosCancelados)) {
            $this->revertirStock($venta);
        }
        // Si se recupera de cancelado → Procesar salida stock nuevamente
        elseif (!in_array($estadoNuevo, $estadosCancelados) && in_array($estadoAnterior, $estadosCancelados)) {
            $this->procesarSalidaStock($venta);
        }
    }

    /**
     * Procesar cambios de pago según el nuevo estado.
     */
    private function procesarCambioPago(Venta $venta, string $estadoNuevo, array $data): void
    {
        if (in_array($estadoNuevo, ['cancelado', 'anulado', 'pendiente'])) {
            $venta->pagos()->delete();
            return;
        }

        if ($estadoNuevo === 'parcial') {
            $metodo = $data['metodo_pago'] ?? 'efectivo';
            $monto  = (float)($data['monto_pagado'] ?? 0);
            $monto  = max(0.0, min($monto, (float) $venta->saldo));
            if ($monto > 0) {
                $venta->pagos()->create(['metodo_pago' => $metodo, 'monto' => $monto]);
            }
            return;
        }

        if ($estadoNuevo === 'pagado') {
            $metodo = $data['metodo_pago'] ?? 'efectivo';
            $saldo  = (float) $venta->saldo;
            if ($saldo > 0) {
                $venta->pagos()->create(['metodo_pago' => $metodo, 'monto' => $saldo]);
            }
        }
    }

    /**
     * Recalcular y actualizar el estado de pago de la venta.
     */
    private function recalcularEstadoPago(Venta $venta, string $estadoNuevo): void
    {
        $montoPagado = (float) $venta->pagos()->sum('monto');
        $estadoPago  = $this->calcularEstadoPago($montoPagado, (float) $venta->total);
        $metodoPago  = $this->calcularMetodoPago($venta);

        $venta->update([
            'estado_pago'  => in_array($estadoNuevo, ['cancelado', 'anulado']) ? $estadoNuevo : $estadoPago,
            'monto_pagado' => $montoPagado,
            'metodo_pago'  => $metodoPago,
        ]);
    }

    /**
     * Calcular estado de pago basado en montos.
     */
    private function calcularEstadoPago(float $montoPagado, float $total): string
    {
        if ($montoPagado >= $total) return 'pagado';
        if ($montoPagado > 0) return 'parcial';
        return 'pendiente';
    }

    /**
     * Calcular método de pago consolidado de una venta.
     */
    private function calcularMetodoPago(Venta $venta): string
    {
        $distinctCount = $venta->pagos()->distinct()->count('metodo_pago');

        if ($distinctCount > 1) return 'mixto';

        return $venta->pagos()->value('metodo_pago') ?? 'efectivo';
    }

    /**
     * Normalizar pagos del request para crear registros de pago.
     */
    private function normalizePayments(array $data, float $total): array
    {
        $metodos = $data['pagos_metodo'] ?? [];
        $montos  = $data['pagos_monto'] ?? [];

        // Compatibilidad con input anterior (monto_pagado/metodo_pago)
        if (empty($metodos) && isset($data['monto_pagado'])) {
            $metodos = [$data['metodo_pago'] ?? 'efectivo'];
            $montos  = [$data['monto_pagado']];
        }

        $payments = [];
        $sum = 0.0;
        foreach ($metodos as $i => $metodo) {
            $monto = (float) ($montos[$i] ?? 0);
            if ($monto <= 0) continue;
            $payments[] = [
                'metodo_pago' => $metodo ?: 'efectivo',
                'monto'       => $monto,
            ];
            $sum += $monto;
        }

        if ($sum - $total > 0.01) {
            throw new Exception('La suma de pagos no puede ser mayor al total de la venta.');
        }

        return $payments;
    }
}
