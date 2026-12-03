<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ComplianceKind extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_required' => 'boolean', 'is_active' => 'boolean', 'blocks_rota' => 'boolean'];
    }

    /** @return list<int> job titles that must hold this certificate */
    public function jobTitleIds(): array
    {
        return \Illuminate\Support\Facades\DB::table('compliance_kind_job_titles')->where('kind_id', $this->id)->pluck('job_title_id')->map(fn ($v) => (int) $v)->all();
    }
}
