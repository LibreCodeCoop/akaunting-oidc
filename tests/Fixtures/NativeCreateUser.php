<?php
declare(strict_types=1);

namespace Modules\Oidc\Tests\Fixtures;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/** Explicit test double, not the Akaunting core job. */
final class NativeCreateUser
{
    public static bool $fail = false;

    public function __construct(private readonly array $data)
    {
    }

    public function handle(): User
    {
        if (self::$fail || (int) Auth::guard('web')->id() !== (int) $this->data['created_by']) {
            throw new RuntimeException('Native authorization denied');
        }
        $user = User::create([
            'name' => $this->data['name'],
            'email' => $this->data['email'],
            'password' => Hash::make($this->data['password']),
            'enabled' => $this->data['enabled'],
            'landing_page' => $this->data['landing_page'],
        ]);
        $user->roles()->attach($this->data['roles']);
        $user->companies()->attach($this->data['companies']);
        return $user;
    }
}
