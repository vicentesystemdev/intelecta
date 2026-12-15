<?php

namespace App\Domains\Academico\Repositories;

use App\Domains\Academico\Models\DecisionHabilitacion;
use App\Domains\Academico\Models\HabilitacionAcademica;
use Illuminate\Support\Collection;

class DecisionHabilitacionRepository
{
    public function para(HabilitacionAcademica $hab, bool $lock = false): Collection
    {
        return DecisionHabilitacion::where('id_hab', $hab->id_hab)->orderBy('id_dec_hab')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get();
    }
}
