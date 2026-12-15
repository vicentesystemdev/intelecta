<?php

namespace App\Domains\Academico\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DecisionHabilitacion extends Model
{
    protected $table = 'decisiones_habilitacion';

    protected $primaryKey = 'id_dec_hab';

    protected $guarded = ['id_dec_hab'];

    // Conservar el instante UTC aunque la sesión PostgreSQL use otra zona.
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return ['vigente_desde_utc' => 'immutable_datetime', 'vigente_hasta_utc' => 'immutable_datetime',
            'revocada_en_utc' => 'immutable_datetime', 'legacy_valor_previo' => 'boolean'];
    }

    public function habilitacion(): BelongsTo
    {
        return $this->belongsTo(HabilitacionAcademica::class, 'id_hab', 'id_hab');
    }
}
