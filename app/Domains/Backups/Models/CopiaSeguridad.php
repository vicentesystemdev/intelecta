<?php

namespace App\Domains\Backups\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CopiaSeguridad extends Model
{
    protected $table = 'copias_seguridad';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $hidden = ['request_key', 'active_slot', 'cobertura'];

    protected function casts(): array
    {
        return ['active_slot' => 'integer', 'bytes' => 'integer', 'cobertura' => 'array', 'iniciado_at' => 'datetime', 'finalizado_at' => 'datetime'];
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
