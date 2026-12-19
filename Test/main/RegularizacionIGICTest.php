<?php

/**
 * This file is part of ModelosIGIC plugin for FacturaScripts.
 * Copyright (C) 2026 Ernesto Serrano <info@ernesto.es>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace FacturaScripts\Test\Plugins;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Almacen;
use FacturaScripts\Dinamic\Model\Asiento;
use FacturaScripts\Dinamic\Model\Empresa;
use FacturaScripts\Dinamic\Model\FacturaCliente;
use FacturaScripts\Dinamic\Model\FacturaProveedor;
use FacturaScripts\Dinamic\Model\FormaPago;
use FacturaScripts\Dinamic\Model\RegularizacionImpuesto;
use FacturaScripts\Plugins\ModelosIGIC\Lib\IGICHelper;
use FacturaScripts\Plugins\ModelosIGIC\Lib\RegularizacionIGIC;
use FacturaScripts\Plugins\ModelosIGIC\Model\DeclaracionIGIC;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Creación y borrado de regularizaciones del Modelo 420 contra la base de datos.
 */
final class RegularizacionIGICTest extends TestCase
{
    use ModelosIGICFixtures;

    protected function tearDown(): void
    {
        $this->cleanFixtures();
    }

    public function testGuardarCreaAsientoCuadradoRegularizacionYDeclaracion(): void
    {
        $this->makeTrimestre();
        $ejercicio = $this->ejercicio();

        $regiva = (new RegularizacionIGIC())->guardar($ejercicio, '2090-01-01', '2090-03-31', 'T1');
        $this->assertNotNull($regiva, $this->recentLog());
        $this->assertSame('T1', $regiva->periodo);

        // asiento cuadrado y bloqueado: 70 repercutido, 28 soportado, 42 a ingresar
        $asiento = new Asiento();
        $this->assertTrue($asiento->load($regiva->idasiento));
        $this->assertTrue($asiento->isBalanced());
        $this->assertFalse((bool) $asiento->editable);
        $this->assertEqualsWithDelta(70.0, $asiento->importe, 0.001);

        $partidas = RegularizacionIGIC::getPartidas($regiva);
        $this->assertCount(3, $partidas);
        $debe = array_sum(array_map(static fn ($p) => $p->debe, $partidas));
        $haber = array_sum(array_map(static fn ($p) => $p->haber, $partidas));
        $this->assertEqualsWithDelta(70.0, $debe, 0.001);
        $this->assertEqualsWithDelta(70.0, $haber, 0.001);

        $declaracion = RegularizacionIGIC::getDeclaracion((int) $regiva->idregiva);
        $this->assertNotNull($declaracion);
        $this->assertSame('420', $declaracion->tipo);
        $this->assertSame('borrador', $declaracion->estado);
        $this->assertEqualsWithDelta(70.0, $declaracion->totaldevengado, 0.001);
        $this->assertEqualsWithDelta(28.0, $declaracion->totaldeducible, 0.001);
        $this->assertEqualsWithDelta(42.0, $declaracion->resultado, 0.001);
        $this->assertCount(1, $declaracion->getFacturasCliente());
        $this->assertCount(1, $declaracion->getFacturasProveedor());
    }

    public function testTwoCompaniesInTheSameQuarterKeepSeparateAmountsAndInvoices(): void
    {
        $this->makeTrimestre();
        $first = $this->ejercicio();
        $company = new Empresa();
        $company->nombre = 'IGIC ' . random_int(100000, 999999);
        $company->nombrecorto = $company->nombre;
        $company->cifnif = 'B' . random_int(10000000, 99999999);
        $company->tipoidfiscal = 'CIF';
        $company->regimeniva = 'General';
        $company->codpais = 'ESP';
        self::assertTrue($company->save(), $this->recentLog());
        $this->fixtures[] = $company;
        $second = $this->ejercicio((int) $company->idempresa);
        self::assertNotSame($first->codejercicio, $second->codejercicio);
        $where = [Where::eq('idempresa', $company->idempresa)];
        $warehouse = Almacen::findWhere($where)->codalmacen;
        $payment = FormaPago::findWhere($where)->codpago;
        $sale = new FacturaCliente();
        $sale->setSubject($this->makeCliente());
        $purchase = new FacturaProveedor();
        $purchase->setSubject($this->makeProveedor());
        $sale->codpago = $purchase->codpago = $payment;
        $this->saveFacturaLineas($sale, '15-02-2090', [['base' => 200.0, 'tipo' => 7]], null, $warehouse);
        $this->saveFacturaLineas($purchase, '17-02-2090', [['base' => 50.0, 'tipo' => 7]], null, $warehouse);
        self::assertSame($second->codejercicio, $sale->codejercicio);
        self::assertSame($second->codejercicio, $purchase->codejercicio);

        $service = new RegularizacionIGIC();
        $annual = new DeclaracionIGIC();
        $annual->tipo = '425';
        $annual->periodo = 'ANUAL';
        $annual->codejercicio = $second->codejercicio;
        $annual->fechainicio = '2090-01-01';
        $annual->fechafin = '2090-12-31';
        self::assertTrue($annual->save(), $this->recentLog());
        $this->fixtures[] = $annual;
        self::assertTrue($annual->guardarFacturas());
        self::assertCount(2, $annual->getFacturas());
        self::assertSame((int) $sale->id(), (int) $annual->getFacturasCliente()[0]->idfactura);
        self::assertSame((int) $purchase->id(), (int) $annual->getFacturasProveedor()[0]->idfactura);
        self::assertFalse($annual->guardarFacturas((int) $first->idempresa));
        self::assertCount(2, $annual->getFacturas());
        $annual->codejercicio = $first->codejercicio;
        self::assertFalse($annual->save());
        $annual->reload();
        self::assertSame($second->codejercicio, $annual->codejercicio);

        foreach ([[$first, 70.0, 28.0], [$second, 14.0, 3.5]] as [$year, $sales, $purchases]) {
            $entry = $service->guardar($year, '2090-01-01', '2090-03-31', 'T1');
            self::assertNotNull($entry, $this->recentLog());
            $return = RegularizacionIGIC::getDeclaracion((int) $entry->idregiva);
            self::assertSame((int) $year->idempresa, $return->getIdEmpresa());
            self::assertSame($year->codejercicio, $return->codejercicio);
            self::assertEqualsWithDelta($sales, $return->totaldevengado, 0.001);
            self::assertEqualsWithDelta($purchases, $return->totaldeducible, 0.001);
            self::assertEqualsWithDelta($sales - $purchases, $return->resultado, 0.001);
            self::assertCount(2, $return->getFacturas());
            $journal = Asiento::find($entry->idasiento);
            self::assertTrue($journal->isBalanced());
            self::assertSame($year->codejercicio, $journal->codejercicio);
            self::assertSame((int) $year->idempresa, (int) $journal->idempresa);
            self::assertEqualsWithDelta($sales, $journal->importe, 0.001);
            $history = DeclaracionIGIC::historyForCompany('420', (int) $year->idempresa);
            self::assertSame([(int) $return->idmodelo], array_map('intval', array_column($history, 'idmodelo')));
            if ($year === $first) {
                self::assertNull($service->actualizar($entry, $second));
                self::assertNotNull(RegularizacionImpuesto::find($entry->idregiva));
                $annual->idregiva = $entry->idregiva;
                self::assertFalse($annual->save());
                $annual->idregiva = null;
                $annual->idrectifica = $return->idmodelo;
                self::assertFalse($annual->save());
                $annual->reload();
            }
        }
    }

    public function testGuardarSinDatosNoCreaNada(): void
    {
        $ejercicio = $this->ejercicio();

        $this->assertNull((new RegularizacionIGIC())->guardar($ejercicio, '2090-07-01', '2090-09-30', 'T3'));
        $this->assertSame(0, $this->contarRegularizaciones());
    }

    public function testGuardarPeriodoSolapadoSeRechaza(): void
    {
        $this->makeTrimestre();
        $servicio = new RegularizacionIGIC();

        $this->assertNotNull($servicio->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1'));
        $this->assertNull($servicio->guardar($this->ejercicio(), '2090-02-01', '2090-02-28', 'T1'));
        $this->assertSame(1, $this->contarRegularizaciones());
    }

    public function testGuardarConFacturasSinAsientoSeRechaza(): void
    {
        $this->makeTrimestre();
        $helper = new class () extends IGICHelper {
            public function hayFacturasSinAsiento(string $fechaInicio, string $fechaFin, ?int $idempresa = null): bool
            {
                return true;
            }
        };

        $servicio = new RegularizacionIGIC($helper);
        $this->assertNull($servicio->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1'));
        $this->assertSame(0, $this->contarRegularizaciones());
    }

    public function testGuardarSinSubcuentaDeCierreSeRechaza(): void
    {
        $this->makeTrimestre();

        // sin la partida de cierre (IVAACR) el asiento no cuadra
        $helper = new class () extends IGICHelper {
            public function calcularRegularizacion(string $fechaInicio, string $fechaFin, string $codEjercicio): array
            {
                return array_slice(parent::calcularRegularizacion($fechaInicio, $fechaFin, $codEjercicio), 0, -1);
            }
        };
        $servicio = new RegularizacionIGIC($helper);
        $this->assertNull($servicio->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1'));

        // y sin la de IVADEU cuando sale a devolver
        $this->makeFacturaProveedor('20-02-' . static::$year, 5000.0);
        $servicio = new RegularizacionIGIC($helper);
        $this->assertNull($servicio->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1'));
        $this->assertSame(0, $this->contarRegularizaciones());
    }

    public function testFalloAMitadDeshaceTodo(): void
    {
        $this->makeTrimestre();
        $asientosAntes = Asiento::count();

        $servicio = new class () extends RegularizacionIGIC {
            protected function crearDeclaracion(RegularizacionImpuesto $regiva, int $idempresa): bool
            {
                return false;
            }
        };

        $this->assertNull($servicio->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1'));
        $this->assertSame(0, $this->contarRegularizaciones(), 'La regularización debe deshacerse');
        $this->assertSame($asientosAntes, Asiento::count(), 'El asiento debe deshacerse');
    }

    public function testFalloDentroDeUnaTransaccionExternaNoLaCierra(): void
    {
        $this->makeTrimestre();
        $servicio = new class () extends RegularizacionIGIC {
            protected function crearDeclaracion(RegularizacionImpuesto $regiva, int $idempresa): bool
            {
                return false;
            }
        };

        $db = new DataBase();
        $db->beginTransaction();
        $this->assertNull($servicio->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1'));
        $this->assertTrue($db->inTransaction(), 'La transacción externa debe seguir abierta');
        $db->rollback();
    }

    public function testEliminarBorraAsientoRegularizacionYDeclaracion(): void
    {
        $this->makeTrimestre();
        $servicio = new RegularizacionIGIC();
        $regiva = $servicio->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1');
        $this->assertNotNull($regiva);
        $idasiento = $regiva->idasiento;

        $this->assertTrue($servicio->eliminar($regiva));
        $this->assertSame(0, $this->contarRegularizaciones());
        $this->assertFalse((new Asiento())->load($idasiento));
        $this->assertNull(RegularizacionIGIC::getDeclaracion((int) $regiva->idregiva));
    }

    public function testEliminarDeclaracionPresentadaNoSePermite(): void
    {
        $this->makeTrimestre();
        $servicio = new RegularizacionIGIC();
        $regiva = $servicio->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1');
        $declaracion = RegularizacionIGIC::getDeclaracion((int) $regiva->idregiva);
        $this->assertTrue($declaracion->marcarPresentado('REF-1', '2090-04-15'));

        $this->assertFalse($servicio->eliminar($regiva));
        $this->assertSame(1, $this->contarRegularizaciones());
    }

    public function testEliminarConRectificativaEnBorradorNoSePermite(): void
    {
        $this->makeTrimestre();
        $servicio = new RegularizacionIGIC();
        $regiva = $servicio->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1');
        $original = RegularizacionIGIC::getDeclaracion((int) $regiva->idregiva);
        $this->assertTrue($original->marcarPresentado('REF-1', '2090-04-15'));
        $this->assertNotNull($original->crearRectificativo());

        // la última declaración es la rectificativa en borrador, pero el original ya se presentó
        $this->assertFalse($servicio->eliminar($regiva));
        $this->assertSame(1, $this->contarRegularizaciones());
        $this->assertTrue($original->reload());
        $this->assertCount(1, $original->getModelosRectificativos());
    }

    public function testEliminarConFalloDeshaceElBorrado(): void
    {
        $this->makeTrimestre();
        $regiva = (new RegularizacionIGIC())->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1');

        $servicio = new class () extends RegularizacionIGIC {
            protected function eliminarTodo(RegularizacionImpuesto $regiva, ?DeclaracionIGIC $declaracion): bool
            {
                $declaracion->delete();
                return false;
            }
        };

        $this->assertFalse($servicio->eliminar($regiva));
        $this->assertNotNull(RegularizacionIGIC::getDeclaracion((int) $regiva->idregiva), 'El borrado debe deshacerse');
    }

    public function testActualizarIncluyeLasFacturasNuevas(): void
    {
        $this->makeTrimestre();
        $servicio = new RegularizacionIGIC();
        $regiva = $servicio->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1');
        $idasiento = $regiva->idasiento;
        $this->makeFacturaCliente('10-03-' . static::$year, 1000.0);

        $nueva = $servicio->actualizar($regiva, $this->ejercicio());
        $this->assertNotNull($nueva, $this->recentLog());
        $this->assertSame('T1', $nueva->periodo);
        $this->assertFalse((new Asiento())->load($idasiento), 'El asiento anterior debe eliminarse');
        $declaracion = RegularizacionIGIC::getDeclaracion((int) $nueva->idregiva);
        $this->assertEqualsWithDelta(112.0, $declaracion->resultado, 0.001);
        $this->assertSame(1, $this->contarRegularizaciones());
    }

    public function testActualizarDeclaracionPresentadaNoSePermite(): void
    {
        $this->makeTrimestre();
        $servicio = new RegularizacionIGIC();
        $regiva = $servicio->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1');
        RegularizacionIGIC::getDeclaracion((int) $regiva->idregiva)->marcarPresentado('REF-1', '2090-04-15');

        $this->assertNull($servicio->actualizar($regiva, $this->ejercicio()));
        $this->assertSame('presentado', RegularizacionIGIC::getDeclaracion((int) $regiva->idregiva)->estado);
    }

    public function testActualizarSinDatosConservaLaAnterior(): void
    {
        $this->makeTrimestre();
        $regiva = (new RegularizacionIGIC())->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1');

        // el recálculo ya no encuentra datos: se deshace el borrado
        $helper = new class () extends IGICHelper {
            public function calcularRegularizacion(string $fechaInicio, string $fechaFin, string $codEjercicio): array
            {
                return [];
            }
        };
        $this->assertNull((new RegularizacionIGIC($helper))->actualizar($regiva, $this->ejercicio()));
        $this->assertNotNull(RegularizacionIGIC::getDeclaracion((int) $regiva->idregiva));
        $this->assertTrue((new Asiento())->load($regiva->idasiento));
    }

    public function testExcepcionDeshaceLaTransaccion(): void
    {
        $this->makeTrimestre();
        $servicio = new class () extends RegularizacionIGIC {
            protected function crearDeclaracion(RegularizacionImpuesto $regiva, int $idempresa): bool
            {
                throw new RuntimeException('fallo simulado');
            }
        };

        try {
            $servicio->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1');
            $this->fail('Se esperaba una excepción');
        } catch (RuntimeException $exception) {
            $this->assertSame('fallo simulado', $exception->getMessage());
        }

        $this->assertFalse((new DataBase())->inTransaction(), 'La transacción no debe quedar abierta');
        $this->assertSame(0, $this->contarRegularizaciones());
    }

    public function testExcepcionAlEliminarDeshaceLaTransaccion(): void
    {
        $this->makeTrimestre();
        $regiva = (new RegularizacionIGIC())->guardar($this->ejercicio(), '2090-01-01', '2090-03-31', 'T1');
        $servicio = new class () extends RegularizacionIGIC {
            protected function eliminarTodo(RegularizacionImpuesto $regiva, ?DeclaracionIGIC $declaracion): bool
            {
                throw new RuntimeException('fallo simulado');
            }
        };

        try {
            $servicio->eliminar($regiva);
            $this->fail('Se esperaba una excepción');
        } catch (RuntimeException $exception) {
            $this->assertSame('fallo simulado', $exception->getMessage());
        }

        $this->assertFalse((new DataBase())->inTransaction(), 'La transacción no debe quedar abierta');
        $this->assertSame(1, $this->contarRegularizaciones());
    }

    public function testGetPartidasSinAsiento(): void
    {
        $this->assertSame([], RegularizacionIGIC::getPartidas(new RegularizacionImpuesto()));
    }

    private function contarRegularizaciones(): int
    {
        return RegularizacionImpuesto::count([
            Where::gte('fechainicio', static::$year . '-01-01'),
            Where::lte('fechafin', static::$year . '-12-31'),
        ]);
    }
}
