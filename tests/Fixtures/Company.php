<?php
declare(strict_types=1);

namespace Modules\Oidc\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

final class Company extends Model
{
    protected $table = 'companies';
    protected $guarded = [];
    public $timestamps = false;

    public function scopeEnabled($query)
    {
        return $query->where('enabled', true);
    }
}
