<?php
declare(strict_types=1);

namespace Modules\Oidc\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

final class User extends Authenticatable
{
    protected $table = 'users';
    protected $guarded = [];
    protected $hidden = ['password'];
    protected $casts = ['enabled' => 'boolean', 'is_admin' => 'boolean', 'is_customer' => 'boolean'];

    public function companies()
    {
        return $this->belongsToMany(Company::class, 'user_companies', 'user_id', 'company_id');
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class, 'user_roles', 'user_id', 'role_id');
    }

    public function can($abilities, $arguments = []): bool
    {
        return $this->is_admin === true;
    }

    public function isCustomer(): bool
    {
        return $this->is_customer === true;
    }
}
