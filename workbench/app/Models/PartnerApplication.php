<?php

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;

/** Workbench demo model behind 合作申請 (the step form demo). */
class PartnerApplication extends Model
{
    public const TYPES = ['person' => '個人', 'company' => '企業'];

    protected $table = 'partner_applications';

    protected $guarded = [];

    protected $hidden = ['password'];

    protected $casts = ['contacts' => 'array'];
}
