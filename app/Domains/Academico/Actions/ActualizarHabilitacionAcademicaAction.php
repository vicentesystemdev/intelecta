<?php

namespace App\Domains\Academico\Actions;

use App\Domains\Academico\DTOs\DecisionHabilitacionData;
use App\Domains\Academico\Models\HabilitacionAcademica;
use App\Domains\Academico\Services\HabilitacionAcademicaService;
use App\Models\User;

class ActualizarHabilitacionAcademicaAction
{
    public function __construct(private readonly HabilitacionAcademicaService $service) {}

    public function execute(HabilitacionAcademica $habilitacion, DecisionHabilitacionData $data, User $actor): HabilitacionAcademica
    {
        return $this->service->decidir($habilitacion, $data, $actor);
    }
}
