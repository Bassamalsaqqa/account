<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Catalog;

use App\Domain\Inventory\Exceptions\InvalidCategoryParentException;
use App\Livewire\Concerns\AuthorizesCatalogManagement;
use App\Livewire\Concerns\HasCatalogFeedback;
use App\Livewire\Concerns\HasTablePageSize;
use App\Models\ProductCategory;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class CategoryIndex extends Component
{
    use AuthorizesCatalogManagement;
    use HasCatalogFeedback;
    use HasTablePageSize;
    use WithPagination;

    #[Locked]
    public ?int $editingId = null;

    public string $name_ar = '';

    public string $name_en = '';

    public ?int $parent_id = null;

    public int $sort_order = 0;

    public bool $active = true;

    public bool $showModal = false;

    public function openCreateModal(): void
    {
        $this->resetCatalogFeedback();

        /** @var User $user */
        $user = auth()->user();
        if (! $user->hasPermissionTo('inventory.product.manage')) {
            abort(403);
        }

        $this->reset(['editingId', 'name_ar', 'name_en', 'parent_id', 'sort_order', 'active']);
        $this->active = true;
        $this->showModal = true;
    }

    public function openEditModal(int $id, CompanyContext $context): void
    {
        $this->resetCatalogFeedback();

        /** @var User $user */
        $user = auth()->user();
        if (! $user->hasPermissionTo('inventory.product.manage')) {
            abort(403);
        }

        $company = $context->company();
        /** @var ProductCategory $category */
        $category = ProductCategory::where('company_id', $company->id)->where('id', $id)->firstOrFail();

        $this->editingId = $category->id;
        $this->name_ar = (string) $category->name_ar;
        $this->name_en = (string) ($category->name_en ?? '');
        $this->parent_id = $category->parent_id;
        $this->sort_order = (int) $category->sort_order;
        $this->active = (bool) $category->active;
        $this->showModal = true;
    }

    public function save(CompanyContext $context): void
    {
        $this->resetCatalogFeedback();

        /** @var User $user */
        $user = auth()->user();
        if (! $user->hasPermissionTo('inventory.product.manage')) {
            abort(403);
        }

        $company = $context->company();

        $validated = $this->validate([
            'name_ar' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'parent_id' => [
                'nullable',
                'integer',
                Rule::exists('product_categories', 'id')->where('company_id', $company->id)->withoutTrashed(),
                Rule::notIn($this->editingId !== null ? [$this->editingId] : []),
            ],
            'sort_order' => ['required', 'integer', 'min:0'],
            'active' => ['required', 'boolean'],
        ], [
            'parent_id.exists' => __('inventory.category_invalid_parent'),
            'parent_id.not_in' => __('inventory.category_invalid_parent'),
        ]);

        $data = [
            'name_ar' => $validated['name_ar'],
            'name_en' => $validated['name_en'] ?: null,
            'parent_id' => $validated['parent_id'] ?: null,
            'sort_order' => $validated['sort_order'],
            'active' => (bool) $validated['active'],
        ];

        try {
            $this->catalogTransaction(function () use ($company, $data): void {
                $category = $this->editingId === null
                    ? new ProductCategory(['company_id' => $company->id])
                    : ProductCategory::where('company_id', $company->id)
                        ->whereKey($this->editingId)->lockForUpdate()->firstOrFail();

                // A valid unchanged save succeeds. A missing row or vetoed save never does.
                if (! $category->fill($data)->save()) {
                    throw new \RuntimeException('Category save was cancelled.');
                }
            });
        } catch (InvalidCategoryParentException) {
            $this->addError('parent_id', __('inventory.category_invalid_parent'));

            return;
        } catch (\Throwable $e) {
            $this->catalogFailure($e, ProductCategory::class);

            return;
        }

        $this->successMessage = __('inventory.category_saved_success');
        $this->showModal = false;
    }

    public function deleteCategory(int $id, CompanyContext $context): void
    {
        $this->resetCatalogFeedback();

        /** @var User $user */
        $user = auth()->user();
        if (! $user->hasPermissionTo('inventory.product.manage')) {
            abort(403);
        }

        $company = $context->company();

        try {
            $error = $this->catalogTransaction(function () use ($company, $id): ?string {
                $category = ProductCategory::where('company_id', $company->id)->whereKey($id)->lockForUpdate()->first();
                if ($category === null) {
                    return __('inventory.catalog_record_unavailable');
                }
                if ($category->children()->where('company_id', $company->id)->lockForUpdate()->first(['id'])) {
                    return __('inventory.category_has_children');
                }
                if ($category->products()->where('company_id', $company->id)->lockForUpdate()->first(['id'])) {
                    return __('inventory.cannot_delete_category_with_products');
                }
                if (! $category->delete()) {
                    throw new \RuntimeException('Category deletion was cancelled.');
                }

                return null;
            });
        } catch (\Throwable $e) {
            $this->catalogFailure($e);

            return;
        }

        if ($error !== null) {
            $this->errorMessage = $error;

            return;
        }
        $this->successMessage = __('inventory.category_deleted_success');
    }

    public function render(CompanyContext $context): View
    {
        $company = $context->company();

        /** @var User $user */
        $user = auth()->user();
        $canManage = $user->hasPermissionTo('inventory.product.manage');

        $categories = ProductCategory::where('company_id', $company->id)
            ->with(['parent', 'products'])
            ->orderBy('sort_order')
            ->orderBy('name_ar')
            ->orderBy('id')->paginate($this->tablePageSize());

        return view('livewire.pages.catalog.category-index', [
            'categories' => $categories,
            'parentOptions' => ProductCategory::where('company_id', $company->id)->orderBy('name_ar')->get(['id', 'name_ar']),
            'canManage' => $canManage,
            'company' => $company,
        ]);
    }
}
