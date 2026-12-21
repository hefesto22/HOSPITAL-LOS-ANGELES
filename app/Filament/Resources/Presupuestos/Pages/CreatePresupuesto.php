<?php

declare(strict_types=1);

namespace App\Filament\Resources\Presupuestos\Pages;

use App\Domain\Enums\RangoEdad;
use App\Domain\Exceptions\PresupuestoException;
use App\Filament\Resources\Presupuestos\PresupuestoResource;
use App\Filament\Resources\Presupuestos\Schemas\PresupuestoForm;
use App\Models\Convenio;
use App\Models\Encuentro;
use App\Models\Expediente;
use App\Models\PlantillaPresupuesto;
use App\Models\Sede;
use App\Services\CotizadorDePresupuesto;
use App\Support\ContextoSede;
use App\Support\TextoCanonico;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * ⚠️ El presupuesto NO lo crea Eloquent con el `$data` del formulario:
 * lo arma `CotizadorDePresupuesto`, que resuelve cada precio contra el
 * tarifario del convenio y congela el número.
 *
 * Dejar que Filament haga el `create()` produciría un encabezado sin
 * renglones y con totales en cero — un presupuesto que dice L 0.00.
 */
class CreatePresupuesto extends CreateRecord
{
    protected static string $resource = PresupuestoResource::class;

    /**
     * A nombre de un paciente registrado, o de quien solo pregunta, con
     * el nombre escrito a mano (Mauricio, 3-dic-2026). Lo que está
     * escondido no llega en `$data` (§9.M15).
     *
     * @param array<string, mixed> $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $sedeId = ContextoSede::actualId();

        if ($sedeId === null) {
            throw new RuntimeException('No hay sede activa: no se puede cotizar sin saber en qué sede.');
        }

        $cotizador = app(CotizadorDePresupuesto::class);

        $sede = Sede::query()->findOrFail($sedeId);
        $convenio = Convenio::query()->findOrFail(is_numeric($data['convenio_id'] ?? null) ? (int) $data['convenio_id'] : 0);

        $deUnPaciente = ($data['para_quien'] ?? null) === PresupuestoForm::A_UN_PACIENTE;

        $expediente = $deUnPaciente && is_numeric($data['expediente_id'] ?? null)
            ? Expediente::query()->find((int) $data['expediente_id'])
            : null;
        $expediente = $expediente instanceof Expediente ? $expediente : null;

        $encuentro = $expediente !== null && is_numeric($data['encuentro_id'] ?? null)
            ? Encuentro::query()->find((int) $data['encuentro_id'])
            : null;
        $encuentro = $encuentro instanceof Encuentro ? $encuentro : null;

        $titulo = is_string($data['titulo'] ?? null) ? $data['titulo'] : PresupuestoForm::TITULO_POR_DEFECTO;
        $notas = is_string($data['notas'] ?? null) ? $data['notas'] : null;
        $aNombreDe = ! $deUnPaciente && is_string($data['a_nombre_de'] ?? null) ? $data['a_nombre_de'] : null;
        $telefono = ! $deUnPaciente && is_string($data['telefono'] ?? null) ? $data['telefono'] : null;
        $rangoEdad = ! $deUnPaciente && is_string($data['rango_edad'] ?? null) ? RangoEdad::tryFrom($data['rango_edad']) : null;

        $plantilla = isset($data['plantilla_id']) && is_numeric($data['plantilla_id'])
            ? PlantillaPresupuesto::query()->with('lineas.item')->find((int) $data['plantilla_id'])
            : null;

        try {
            $presupuesto = $plantilla instanceof PlantillaPresupuesto
                ? $cotizador->desdePlantilla(
                    plantilla: $plantilla,
                    expediente: $expediente,
                    convenio: $convenio,
                    sede: $sede,
                    fecha: now(),
                    encuentro: $encuentro,
                    titulo: $titulo,
                    aNombreDe: $aNombreDe,
                    telefono: $telefono,
                    rangoEdad: $rangoEdad,
                )
                : $cotizador->abrirBorrador(
                    expediente: $expediente,
                    convenio: $convenio,
                    sede: $sede,
                    titulo: $titulo,
                    encuentro: $encuentro,
                    aNombreDe: $aNombreDe,
                    telefono: $telefono,
                    rangoEdad: $rangoEdad,
                );
        } catch (PresupuestoException $e) {
            Notification::make()
                ->danger()
                ->title('No se creó')
                ->body($e->getMessage())
                ->persistent()
                ->send();

            $this->halt();

            throw $e;
        }

        if ($notas !== null) {
            $presupuesto->update(['notas' => TextoCanonico::parrafoEnMayusculas($notas)]);
        }

        return $presupuesto->refresh();
    }

    /**
     * Al listado no: a la edición, que es donde están los renglones.
     * Un presupuesto recién creado casi siempre necesita un ajuste.
     */
    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
