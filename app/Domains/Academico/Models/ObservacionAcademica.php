<?php

namespace App\Domains\Academico\Models;

use Illuminate\Database\Eloquent\Model;

class ObservacionAcademica extends Model
{
    protected $table = 'observaciones_academicas';

    protected $primaryKey = 'id_obs_acad';

    protected $guarded = ['id_obs_acad'];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return ['emitida_en_utc' => 'immutable_datetime', 'resuelta_en_utc' => 'immutable_datetime'];
    }
}
