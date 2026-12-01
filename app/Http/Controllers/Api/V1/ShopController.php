<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ShopResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => new ShopResource($request->user()->shop)]);
    }

    public function update(Request $request): JsonResponse
    {
        if (! $request->user()->isOwner()) {
            throw DomainRuleException::forbidden('Action réservée au propriétaire.');
        }
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $shop = $request->user()->shop;
        $shop->forceFill($data)->save();

        return response()->json(['data' => new ShopResource($shop)]);
    }
}
