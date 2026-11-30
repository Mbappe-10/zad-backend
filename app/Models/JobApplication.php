<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JobApplication extends Model
{
    public const KINDS = ['job', 'partnership', 'influencer', 'agency'];

    public const AREAS = ['التقنية والمنتج', 'العمليات', 'تجربة العميل', 'المبيعات والشراكات', 'أخرى'];

    public const STATUSES = ['new', 'reviewed', 'contacted', 'accepted', 'rejected'];

    protected $fillable = ['kind', 'name', 'phone', 'email', 'area', 'area_other', 'city', 'tiktok', 'snapchat', 'instagram', 'company', 'message', 'status', 'ip_hash'];

    protected $hidden = ['ip_hash'];
}
