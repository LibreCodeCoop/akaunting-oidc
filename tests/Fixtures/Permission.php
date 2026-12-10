<?php
declare(strict_types=1);

namespace Modules\Oidc\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

final class Permission extends Model
{
    protected $table = 'permissions';
    protected $guarded = [];
    public $timestamps = false;
}
