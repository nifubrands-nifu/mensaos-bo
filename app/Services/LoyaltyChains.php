<?php

namespace App\Services;

use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * A chain groups stores that share loyalty: programs, campaigns and combos scoped to a chain apply only in its stores, and guests are shared by the whole business.
 * Moving a store between chains changes what its guests can use, so it is deliberate: the impact is shown first, the store code must be typed, and a store with open holds
 * or unresolved offline exceptions on wallets of its old chain cannot move until they are settled.
 */
class LoyaltyChains
{
    public function create(User $by, string $name, ?string $notes): int
    {
        $by->allows('loyalty.manage') || throw new ApiError('You may not manage chains.', 'FORBIDDEN', 403);
        $name = mb_substr(trim($name), 0, 80);
        $name !== '' || throw new ApiError('Give the chain a name.', 'VALIDATION_FAILED', 422);
        DB::table('loyalty_chains')->where('name', $name)->exists() && throw new ApiError('That chain already exists.', 'DUPLICATE', 409);
        $id = DB::table('loyalty_chains')->insertGetId(['name' => $name, 'notes' => $notes, 'created_at' => now(), 'updated_at' => now()]);
        Audit::record('chain.create', 'loyalty_chain', $id, null, ['name' => $name], null, null, $by->id);

        return $id;
    }

    /** What changes for a store if it leaves its current chain. @return array<string, int> */
    public function impact(Site $site): array
    {
        $old = $site->chain_id;
        $scoped = fn (string $t) => DB::table($t)->where('status', 'active')->where('chain_id', $old)->whereNull('site_ids')->count();
        $accts = $old ? DB::table('wallet_accounts as a')->join('wallet_programs as p', 'p.id', '=', 'a.program_id')->where('p.chain_id', $old)->whereNull('p.site_ids')->count() : 0;
        $progIds = $old ? DB::table('wallet_programs')->where('chain_id', $old)->pluck('id') : collect();

        return ['campaigns' => $scoped('loyalty_campaigns'), 'combos' => $scoped('combos'), 'programs' => $scoped('wallet_programs'), 'wallet_accounts' => $accts,
            'open_holds' => DB::table('wallet_holds as h')->join('wallet_accounts as a', 'a.id', '=', 'h.account_id')->whereIn('a.program_id', $progIds)->where('h.site_id', $site->id)->where('h.state', 'held')->count(),
            'open_exceptions' => DB::table('wallet_exceptions as e')->join('wallet_accounts as a', 'a.id', '=', 'e.account_id')->whereIn('a.program_id', $progIds)->where('e.status', 'open')->count()];
    }

    public function moveSite(User $by, Site $site, ?int $chainId, string $typedCode, string $reason): void
    {
        $by->allows('loyalty.manage') || throw new ApiError('You may not manage chains.', 'FORBIDDEN', 403);
        strcasecmp(trim($typedCode), (string) $site->code) === 0 || throw new ApiError('Type the store code to confirm.', 'VALIDATION_FAILED', 422);
        trim($reason) !== '' || throw new ApiError('Give a reason.', 'VALIDATION_FAILED', 422);
        $chainId && ! DB::table('loyalty_chains')->where('id', $chainId)->exists() && throw new ApiError('That chain does not exist.', 'NOT_FOUND', 404);
        if ((int) $site->chain_id === (int) $chainId) {
            return;
        }
        $i = $this->impact($site);
        if ($i['open_holds'] > 0) {
            throw new ApiError('This store has '.$i['open_holds'].' open wallet hold(s). Release or use them first.', 'HAS_OPEN_HOLDS', 409);
        }
        if ($i['open_exceptions'] > 0) {
            throw new ApiError('There are '.$i['open_exceptions'].' unresolved wallet exception(s) on this chain. Settle them first.', 'HAS_OPEN_EXCEPTIONS', 409);
        }
        $before = $site->chain_id;
        $site->update(['chain_id' => $chainId]);
        Audit::record('chain.move_site', 'site', $site->id, ['chain_id' => $before], ['chain_id' => $chainId, 'impact' => $i], $reason, $site->id, $by->id);
    }
}
