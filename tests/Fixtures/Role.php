<?php
declare(strict_types=1);

namespace Modules\Oidc\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

final class Role extends Model
{
    protected $table = 'roles';
    protected $guarded = [];
    public $timestamps = false;

    public function permissions()
    {
        return $this->belongsToMany(Permission::class, 'role_permissions', 'role_id', 'permission_id');
    }
}
