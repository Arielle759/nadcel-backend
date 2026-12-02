<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Classe d'association EmployeSalonService : tel employé réalise tel
 * service dans tel salon. Le salon est rempli automatiquement à partir de
 * l'offre de service, pour que chaque ligne porte le triplet complet.
 *
 * @property int $id
 * @property int $employee_id
 * @property int $salon_id
 * @property int $service_id
 */
class EmployeeSalonService extends Pivot
{
    protected $table = 'employee_salon_service';

    public $incrementing = true;

    // Rempli juste avant l'insertion (et non par un événement de modèle, que
    // les seeders désactivent) : chaque ligne porte toujours le triplet.
    protected function performInsert(\Illuminate\Database\Eloquent\Builder $query)
    {
        if (empty($this->salon_id)) {
            $this->salon_id = Service::withTrashed()->whereKey($this->service_id)->value('salon_id');
        }

        return parent::performInsert($query);
    }
}
