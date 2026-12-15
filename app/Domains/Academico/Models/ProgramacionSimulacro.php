<?php

namespace App\Domains\Academico\Models;

use Illuminate\Database\Eloquent\Model;

class ProgramacionSimulacro extends Model
{
    protected $table = 'programaciones_simulacro';

    protected $primaryKey = 'id_prog_sim';

    protected $guarded = ['id_prog_sim'];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return ['antes' => 'array', 'despues' => 'array', 'excepcion_hoy' => 'boolean', 'registrada_en_utc' => 'immutable_datetime'];
    }
}
