<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Manual and never scheduled: the operator applies the six-month retention period (J2) through --before. */
class PurgeNotifications extends Command
{
    public const CONFIRMATION = 'PURGE-NOTIFICATIONS';

    protected $signature = 'notifications:purge
        {--before= : Obligatorio, AAAA-MM-DD: elimina las creadas antes de las 00:00 UTC de ese día}
        {--confirm= : Confirmación exacta PURGE-NOTIFICATIONS; sin ella es un simulacro}
        {--chunk=1000 : Filas por lote de borrado (1-10000)}';

    protected $description = 'Elimina notificaciones internas antiguas, leídas o no (simulacro por defecto)';

    public function handle(): int
    {
        $before = $this->before();
        if ($before === null) {
            $this->error('Indica --before=AAAA-MM-DD con una fecha válida que no sea futura. No se ha consultado ni modificado ningún dato.');

            return self::FAILURE;
        }
        $chunk = (string) $this->option('chunk');
        if (preg_match('/^\d{1,5}$/D', $chunk) !== 1 || (int) $chunk < 1 || (int) $chunk > 10000) {
            $this->error('Valor --chunk no válido: debe ser un entero entre 1 y 10000. No se ha consultado ni modificado ningún dato.');

            return self::FAILURE;
        }
        $confirm = $this->option('confirm');
        if ($confirm !== null && $confirm !== self::CONFIRMATION) {
            $this->error('Confirmación incorrecta. Debe ser exactamente '.self::CONFIRMATION.'. No se ha consultado ni modificado ningún dato.');

            return self::FAILURE;
        }

        $total = $this->targets($before)->count();
        $unread = $this->targets($before)->whereNull('read_at')->count();
        $this->line('Límite: anteriores a '.$before->format('Y-m-d H:i').' UTC.');
        if ($confirm === null) {
            $this->line('MODO: SIMULACRO (DRY RUN). No se elimina ni se modifica nada.');
            $this->line("Notificaciones que se eliminarían: {$total} ({$unread} sin leer)");
            $this->line('Para eliminar de verdad: --confirm='.self::CONFIRMATION);

            return self::SUCCESS;
        }

        $deleted = 0;
        try {
            // By primary key, so that a delivery in progress is never blocked by the scan.
            while (($ids = $this->targets($before)->limit((int) $chunk)->pluck('id'))->isNotEmpty()) {
                $deleted += DB::table('notifications')->whereIn('id', $ids)->delete();
            }
        } catch (Throwable $exception) {
            $this->error('ELIMINACIÓN INTERRUMPIDA. Cada lote es atómico, pero la operación completa no es transaccional.');
            $this->line("Notificaciones eliminadas antes del fallo: {$deleted}. Es seguro volver a ejecutar el comando.");
            $this->line('Causa: '.class_basename($exception));

            return self::FAILURE;
        }
        $this->info("ELIMINACIÓN COMPLETADA. Notificaciones eliminadas: {$deleted} (previstas: {$total}, {$unread} sin leer).");

        return self::SUCCESS;
    }

    private function targets(CarbonImmutable $before): Builder
    {
        return DB::table('notifications')->where('created_at', '<', $before->format('Y-m-d H:i:s.u'));
    }

    private function before(): ?CarbonImmutable
    {
        $value = $this->option('before');
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }
        $before = CarbonImmutable::parse($value, 'UTC')->startOfDay();

        return $before->isFuture() ? null : $before;
    }
}
