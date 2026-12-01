<?php

namespace App\Services;

use App\Enums\Permission;
use App\Exceptions\DomainRuleException;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function create(User $actor, array $data): Product
    {
        $this->assertManage($actor);
        $this->assertCategory($data['category_id'] ?? null);
        $p = new Product();
        $p->forceFill([
            'shop_id' => $actor->shop_id, 'name' => trim($data['name']), 'unit_price' => $data['unit_price'],
            'category_id' => $data['category_id'] ?? null, 'is_active' => true,
        ])->save();
        $this->audit->change('product', $p->id, 'create', $actor->shop_id, $actor, null, $p->only(['name', 'unit_price']));

        return $p;
    }

    /** Le changement de prix n'affecte jamais les ventes passées (prix figé dans chaque vente). */
    public function update(User $actor, Product $p, array $data): Product
    {
        $this->assertManage($actor);
        if (array_key_exists('category_id', $data)) {
            $this->assertCategory($data['category_id']);
        }
        $before = $p->only(['name', 'unit_price', 'category_id']);
        $p->forceFill([
            'name' => isset($data['name']) ? trim($data['name']) : $p->name,
            'unit_price' => $data['unit_price'] ?? $p->unit_price,
            'category_id' => array_key_exists('category_id', $data) ? $data['category_id'] : $p->category_id,
        ])->save();
        $this->audit->change('product', $p->id, 'update', $actor->shop_id, $actor, $before, $p->only(['name', 'unit_price', 'category_id']));

        return $p;
    }

    public function setActive(User $actor, Product $p, bool $active): Product
    {
        $this->assertManage($actor);
        $p->forceFill(['is_active' => $active])->save();
        $this->audit->change('product', $p->id, $active ? 'activate' : 'deactivate', $actor->shop_id, $actor);

        return $p;
    }

    /** Suppression possible uniquement si le produit n'a jamais été utilisé ; sinon, désactivation. */
    public function delete(User $actor, Product $p): void
    {
        $this->assertManage($actor);
        if (Sale::query()->where('product_id', $p->id)->exists()) {
            throw DomainRuleException::conflict('Ce produit a déjà été vendu : désactivez-le plutôt que de le supprimer.', 'product_in_use');
        }
        if ($p->photo_path) {
            Storage::disk(config('mcom.private_disk'))->delete($p->photo_path);
        }
        $this->audit->change('product', $p->id, 'delete', $actor->shop_id, $actor, $p->only(['name']));
        $p->delete();
    }

    public function storePhoto(User $actor, Product $p, UploadedFile $file): Product
    {
        $this->assertManage($actor);
        $ext = match ($file->getMimeType()) {            // type MIME réel, déduit du contenu
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
            default => throw new DomainRuleException('Format d\'image non autorisé.', 'invalid_image'),
        };
        $path = 'shops/'.$actor->shop_id.'/products/'.Str::uuid().'.'.$ext;   // nom généré, jamais celui du client
        Storage::disk(config('mcom.private_disk'))->putFileAs(dirname($path), $file, basename($path));
        if ($p->photo_path) {
            Storage::disk(config('mcom.private_disk'))->delete($p->photo_path);
        }
        $p->forceFill(['photo_path' => $path])->save();

        return $p;
    }

    public function createCategory(User $actor, string $name): ProductCategory
    {
        $this->assertManage($actor);
        $name = trim($name);
        if (ProductCategory::query()->where('name', $name)->exists()) {
            throw DomainRuleException::conflict('Cette catégorie existe déjà.', 'category_exists');
        }
        $c = new ProductCategory();
        $c->forceFill(['shop_id' => $actor->shop_id, 'name' => $name])->save();

        return $c;
    }

    private function assertManage(User $actor): void
    {
        if (! $actor->hasPermission(Permission::ProductsManage)) {
            throw DomainRuleException::forbidden();
        }
    }

    private function assertCategory(?string $id): void
    {
        if ($id !== null && ! ProductCategory::query()->whereKey($id)->exists()) {
            throw DomainRuleException::notFound('Catégorie introuvable.');
        }
    }
}
