<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductController extends Controller
{
    public function __construct(private readonly ProductService $products) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Product::class);
        $v = $request->validate([
            'search' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:all,active,inactive'],
            'category_id' => ['nullable', 'uuid'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $q = Product::query()->with('category')->orderBy('name')
            ->when($v['search'] ?? null, fn ($q, $s) => $q->where('name', 'like', '%'.addcslashes($s, '%_\\').'%'))
            ->when($v['category_id'] ?? null, fn ($q, $c) => $q->where('category_id', $c));
        // Un employé sans droit de gestion ne voit que les produits actifs.
        $status = $request->user()->hasPermission(\App\Enums\Permission::ProductsManage) ? ($v['status'] ?? 'all') : 'active';
        $q->when($status === 'active', fn ($q) => $q->where('is_active', true))->when($status === 'inactive', fn ($q) => $q->where('is_active', false));

        return response()->json(ProductResource::collection($q->paginate($v['per_page'] ?? 100))->response()->getData(true));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $p = $this->find($id);
        Gate::authorize('view', $p);

        return response()->json(['data' => new ProductResource($p)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:120'],
            'unit_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'category_id' => ['nullable', 'uuid'],
        ]);

        return response()->json(['data' => new ProductResource($this->products->create($request->user(), $data))], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:1', 'max:120'],
            'unit_price' => ['sometimes', 'numeric', 'min:0', 'max:999999999'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        return response()->json(['data' => new ProductResource($this->products->update($request->user(), $this->find($id), $data))]);
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => new ProductResource($this->products->setActive($request->user(), $this->find($id), true))]);
    }

    public function deactivate(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => new ProductResource($this->products->setActive($request->user(), $this->find($id), false))]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->products->delete($request->user(), $this->find($id));

        return response()->json(['message' => 'Produit supprimé.']);
    }

    public function uploadPhoto(Request $request, string $id): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.config('mcom.photo_max_kb')]]);

        return response()->json(['data' => new ProductResource($this->products->storePhoto($request->user(), $this->find($id), $request->file('photo')))]);
    }

    /** Les photos sont privées : elles ne sont servies qu'à un utilisateur autorisé de la boutique. */
    public function photo(Request $request, string $id): StreamedResponse
    {
        $p = $this->find($id);
        Gate::authorize('view', $p);
        $disk = Storage::disk(config('mcom.private_disk'));
        if (! $p->photo_path || ! $disk->exists($p->photo_path)) {
            throw DomainRuleException::notFound();
        }

        return $disk->response($p->photo_path, null, ['Cache-Control' => 'private, max-age=300', 'Content-Disposition' => 'inline']);
    }

    public function categories(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Product::class);

        return response()->json(['data' => ProductCategory::query()->orderBy('name')->get(['id', 'name'])]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:1', 'max:80']]);
        $c = $this->products->createCategory($request->user(), $data['name']);

        return response()->json(['data' => ['id' => $c->id, 'name' => $c->name]], 201);
    }

    private function find(string $id): Product
    {
        return Product::query()->with('category')->find($id) ?? throw DomainRuleException::notFound('Produit introuvable.');
    }
}
