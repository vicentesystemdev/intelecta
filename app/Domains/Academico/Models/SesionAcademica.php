<?php

namespace App\Domains\Academico\Models;

use Illuminate\Database\Eloquent\Model;

class SesionAcademica extends Model
{
    protected $table = 'sesiones_academicas';

    protected $primaryKey = 'id_sesion';

    protected $guarded = ['id_sesion'];

    protected function casts(): array
    {
        return ['inicio_at' => 'immutable_datetime', 'fin_at' => 'immutable_datetime'];
    }
}
