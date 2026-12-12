<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\StockItem;
use App\Models\Storage;
use App\Services\StorageRequisitionService;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The kitchen screen asks for stock from another storage directly: the options to choose from, and the request itself. */
class KitchenRequisitionSyncController extends Controller
{
    public function __construct(private readonly StorageRequisitionService $svc) {}

    public function options(Request $r): JsonResponse
    {
        /** @var Site $site */
        $site = $r->attributes->get('site');

        return response()->json(['ok' => true,
            'storages' => Storage::where('site_id', $site->id)->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'purpose'])->map(fn ($s) => ['id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'purpose' => $s->purpose])->all(),
            'items' => StockItem::where('is_active', true)->where(fn ($q) => $q->whereNull('item_type')->orWhere('item_type', '!=', 'service'))->orderBy('name')->limit(2000)->get(['id', 'code', 'name', 'unit'])->all()]);
    }

    public function store(Request $r): JsonResponse
    {
        /** @var Site $site */
        $site = $r->attributes->get('site');
        $v = $r->validate(['key' => ['required', 'string', 'max:60'], 'by' => ['required', 'string', 'max:80'], 'from_storage_id' => ['required', 'integer'], 'to_storage_id' => ['required', 'integer'],
            'lines' => ['required', 'array', 'min:1', 'max:60'], 'lines.*.stock_item_id' => ['required', 'integer'], 'lines.*.qty' => ['required', 'numeric', 'gt:0']]);
        try {
            $req = $this->svc->requestFromTill($site->id, $v['from_storage_id'], $v['to_storage_id'], $v['lines'], $v['by'], $v['key']);
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'error' => collect($e->errors())->flatten()->first(), 'code' => 'INVALID'], 422);
        } catch (ApiError $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode], $e->status);
        }

        return response()->json(['ok' => true, 'number' => $req->number, 'status' => $req->status]);
    }
}
