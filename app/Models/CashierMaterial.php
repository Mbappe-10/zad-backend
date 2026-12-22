<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CashierMaterial extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        static::saved(function (self $material): void {
            if (! $material->wasRecentlyCreated && ! $material->wasChanged('unit_cost')) {
                return;
            }
            if ((float) $material->unit_cost <= 0 || ! \Illuminate\Support\Facades\Schema::hasTable('cashier_material_prices')) {
                return;
            }
            $last = \Illuminate\Support\Facades\DB::table('cashier_material_prices')->where('material_id', $material->id)->orderByDesc('id')->value('unit_cost');
            if ($last !== null && abs((float) $last - (float) $material->unit_cost) < 0.0005) {
                return;
            }
            \Illuminate\Support\Facades\DB::table('cashier_material_prices')->insert([
                'material_id' => $material->id, 'store_id' => $material->store_id, 'unit_cost' => $material->unit_cost,
                'previous_cost' => $last, 'created_at' => now(),
            ]);
        });
    }

    protected function casts(): array
    {
        return ['quantity' => 'float', 'unit_cost' => 'float', 'low_alert' => 'float', 'pack_size' => 'float'];
    }
}
