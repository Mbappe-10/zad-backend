<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Store extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'stores';

    protected $fillable = [
        'productive_family_id',
        'city_id',
        'admin_location_text',
        'name_ar',
        'name_en',
        'slug',
        'description_ar',
        'description_en',
        'logo_path',
        'cover_path',
        'status',
        'is_open',
        'rating',
        'rating_count',
        'working_hours',
        'pickup_address',
        'pickup_latitude',
        'pickup_longitude',
        'storefront_design',
        'family_logo_changes',
        'family_name_changed_at',
    ];

    /**
     * موقع الاستلام تشغيلي وسري، ولا يُرسل تلقائيًا في واجهات العملاء.
     * واجهة المندوب تعيده يدويًا بعد التحقق من إسناد الطلب إليه.
     */
    protected $hidden = [
        'admin_location_text',
        'pickup_address',
        'pickup_latitude',
        'pickup_longitude',
    ];

    protected function casts(): array
    {
        return [
            'is_open' => 'boolean',
            'rating' => 'decimal:2',
            'rating_count' => 'integer',
            'working_hours' => 'array',
            'pickup_latitude' => 'decimal:7',
            'pickup_longitude' => 'decimal:7',
            'storefront_design' => 'array',
            'founder_page' => 'array',
            'founder_page_granted_until' => 'datetime',
            'family_logo_changes' => 'integer',
            'family_name_changed_at' => 'datetime',
        ];
    }

    public function productiveFamily(): BelongsTo
    {
        return $this->belongsTo(ProductiveFamily::class, 'productive_family_id');
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}


