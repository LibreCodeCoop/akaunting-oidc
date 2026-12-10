<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Providers;

use Illuminate\Support\ServiceProvider;

/** Company module manifest entry. Global registration is Composer-owned. */
final class Main extends ServiceProvider
{
    public function register(): void
    {
        if (!$this->app->providerIsLoaded(Guest::class)) {
            $this->app->register(Guest::class);
        }
    }
}
