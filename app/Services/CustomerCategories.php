<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * Customer categories (VIP, staff, birthday, rank). A guest can belong to several unless the category sits in an exclusive group, where a new one replaces the old.
 * Assigning and excluding keep history: a membership is ended, never deleted, with its source, campaign and reason.
 */
class CustomerCategories
{
    public function __construct(private readonly LoyaltyEvents $events) {}

    public function create(User $by, string $code, string $name, ?string $group): object
    {
        $by->allows('loyalty.manage') || throw new ApiError('You may not change categories.', 'FORBIDDEN', 403);
        $code = strtoupper(trim($code));
        preg_match('/^[A-Z0-9_-]{2,30}$/', $code) || throw new ApiError('A code uses letters, digits, dash and underscore.', 'VALIDATION_FAILED', 422);
        DB::table('customer_categories')->where('code', $code)->exists() && throw new ApiError('That code is already used.', 'DUPLICATE', 409);
        $id = DB::table('customer_categories')->insertGetId(['code' => $code, 'name' => mb_substr(trim($name), 0, 80) ?: $code, 'exclusive_group' => ($g = trim((string) $group)) !== '' ? mb_substr($g, 0, 30) : null, 'created_at' => now(), 'updated_at' => now()]);
        Audit::record('category.create', 'customer_category', $id, null, ['code' => $code], null, null, $by->id);

        return DB::table('customer_categories')->find($id);
    }

    /** @return list<string> the codes a guest belongs to today */
    public function codesFor(int $customerId): array
    {
        $d = now()->toDateString();

        return DB::table('customer_category_members as m')->join('customer_categories as c', 'c.id', '=', 'm.category_id')->where('m.customer_id', $customerId)->whereNull('m.ended_at')
            ->where('m.effective_from', '<=', $d)->where(fn ($q) => $q->whereNull('m.effective_to')->orWhere('m.effective_to', '>=', $d))->pluck('c.code')->map(fn ($x) => strtoupper($x))->all();
    }

    public function assign(Customer $c, string $code, string $source = 'manual', ?int $campaignId = null, ?string $reason = null, ?int $days = null): bool
    {
        $cat = DB::table('customer_categories')->where('code', strtoupper($code))->first() ?: throw new ApiError('That category does not exist.', 'NOT_FOUND', 404);
        if (in_array($cat->code, $this->codesFor($c->id), true)) {
            return false;
        }
        DB::transaction(function () use ($c, $cat, $source, $campaignId, $reason, $days) {
            if ($cat->exclusive_group) {   // ranks: the old one in the group ends first, so there is never a conflict
                $ids = DB::table('customer_categories')->where('exclusive_group', $cat->exclusive_group)->pluck('id');
                DB::table('customer_category_members')->where('customer_id', $c->id)->whereIn('category_id', $ids)->whereNull('ended_at')->update(['ended_at' => now()]);
            }
            DB::table('customer_category_members')->insert(['customer_id' => $c->id, 'category_id' => $cat->id, 'effective_from' => now()->toDateString(), 'effective_to' => $days ? now()->addDays($days)->toDateString() : null,
                'source' => $source, 'campaign_id' => $campaignId, 'reason' => $reason ? mb_substr($reason, 0, 200) : null, 'created_at' => now()]);
        });
        $this->events->emit('category.changed', ['customer_id' => $c->id, 'category' => $cat->code, 'change' => 'assigned'], 'cat:'.$c->id.':'.$cat->code.':'.now()->format('YmdHi'));

        return true;
    }

    public function exclude(Customer $c, string $code, string $source = 'manual', ?int $campaignId = null, ?string $reason = null, ?string $thenAssign = null): bool
    {
        $cat = DB::table('customer_categories')->where('code', strtoupper($code))->first() ?: throw new ApiError('That category does not exist.', 'NOT_FOUND', 404);
        $n = DB::table('customer_category_members')->where('customer_id', $c->id)->where('category_id', $cat->id)->whereNull('ended_at')->update(['ended_at' => now(), 'reason' => $reason ? mb_substr($reason, 0, 200) : DB::raw('reason')]);
        $n && $this->events->emit('category.changed', ['customer_id' => $c->id, 'category' => $cat->code, 'change' => 'excluded'], 'cat:'.$c->id.':'.$cat->code.':ex:'.now()->format('YmdHi'));
        $thenAssign && $this->assign($c, $thenAssign, $source, $campaignId, $reason);

        return $n > 0;
    }
}
