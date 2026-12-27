<?php

namespace App\Services\App;

/**
 * What a family may answer on a paid order besides «ready» and «live preparation».
 * Controlled from the dashboard (orders_sales), never by a flag baked into an app build.
 */
class FamilyOrderChoices
{
    public function __construct(private readonly PlatformOperationGate $gate) {}

    public function apologyEnabled(): bool
    {
        return (bool) config('zad_v4_family_actions.enabled', false)
            || $this->gate->enabled('orders_sales', 'familyApologyEnabled', true);
    }

    public function extensionEnabled(): bool
    {
        return $this->gate->enabled('orders_sales', 'familyExtensionEnabled',
            (bool) config('zad_v4_family_actions.extension_enabled', false));
    }

    public function anyEnabled(): bool
    {
        return $this->apologyEnabled() || $this->extensionEnabled();
    }
}
