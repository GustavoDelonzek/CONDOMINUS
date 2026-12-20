<?php

namespace App\Traits;

use App\Tenancy\TenantContext;

trait HasCondominiumContext
{
    public function validated($key = null, $default = null): array
    {
        $validated = parent::validated($key, $default);

        $tenant = app(TenantContext::class);

        if ($tenant->has()) {
            $validated['membership'] = $tenant->membership();
        }

        return $validated;
    }
}
