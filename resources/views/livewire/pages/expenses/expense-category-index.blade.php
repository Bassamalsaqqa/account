<div class="mx-auto max-w-4xl space-y-3" data-entry-form>
    <x-payment-entry-header :title="__('expenses.categories')" :back-href="route('expenses.index')" :back-label="__('expenses.expenses')" />

    @if (session()->has('success'))
        <p role="status" class="text-sm font-semibold text-success">{{ session('success') }}</p>
    @endif

    <form wire:submit="createCategory" novalidate data-entry-start="name" class="space-y-3 rounded-card bg-surface p-4">
        <x-form-attention />
        <div class="grid gap-3 sm:grid-cols-2">
            @foreach (['nameAr' => 'name_ar', 'nameEn' => 'name_en', 'code' => 'code'] as $field => $label)
                <div>
                    <label for="category-{{ $field }}" class="mb-1 block text-sm font-semibold">{{ __('expenses.'.$label) }} {{ $field === 'nameEn' ? '' : '*' }}</label>
                    <x-text-input id="category-{{ $field }}" type="text" wire:model="{{ $field }}" :dir="$field === 'nameAr' ? 'rtl' : 'ltr'"
                        :placeholder="match ($field) {
                            'nameAr' => __('expenses.category_name_hint'),
                            'nameEn' => __('common.optional'),
                            'code' => __('expenses.category_code_hint'),
                        }"
                        :required="$field !== 'nameEn'" class="w-full text-base lg:text-sm"
                        :aria-invalid="$errors->has($field) ? 'true' : 'false'"
                        :aria-describedby="$errors->has($field) ? 'category-'.$field.'-error' : null" />
                    @error($field) <span id="category-{{ $field }}-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
                </div>
            @endforeach
            <div class="min-w-0">
                <label for="category-ledger" class="mb-1 block text-sm font-semibold">{{ __('expenses.ledger_account') }} *</label>
                <x-select-input id="category-ledger" wire:model="ledgerAccountId" required class="w-full"
                    :aria-invalid="$errors->has('ledgerAccountId') ? 'true' : 'false'"
                    :aria-describedby="$errors->has('ledgerAccountId') ? 'category-ledger-error' : null">
                    <option value="">{{ __('expenses.select_account') }}</option>
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}">{{ $account->code }} — {{ $account->displayName() }}</option>
                    @endforeach
                </x-select-input>
                @error('ledgerAccountId') <span id="category-ledger-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
            </div>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <label for="category-active" class="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-semibold">
                <input id="category-active" type="checkbox" wire:model="active" class="size-5 rounded accent-primary">
                {{ __('expenses.active') }}
            </label>
            <x-primary-button wire:loading.attr="disabled" wire:target="createCategory" class="min-h-11">
                <span wire:loading.remove wire:target="createCategory">{{ __('expenses.create_category') }}</span>
                <span wire:loading wire:target="createCategory" role="status">{{ __('expenses.saving') }}</span>
            </x-primary-button>
        </div>
    </form>

    <!-- Categories List -->
    <div class="rounded-card bg-surface overflow-hidden">
        <div class="overflow-x-auto">
            <table class="data-table data-table--responsive merchant-table w-full text-sm text-start">
                <thead class="bg-surface-soft border-b border-border text-xs uppercase text-text-muted">
                    <tr>
                        <th class="px-4 py-3 text-start">{{ __('expenses.code') }}</th>
                        <th class="px-4 py-3 text-start">{{ __('expenses.name_ar') }}</th>
                        <th class="px-4 py-3 text-start">{{ __('expenses.name_en') }}</th>
                        <th class="px-4 py-3 text-start">{{ __('expenses.ledger_account') }}</th>
                        <th class="px-4 py-3 text-start">{{ __('expenses.status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse($categories as $cat)
                        @php($ledgerLabel = $cat->ledgerAccount ? $cat->ledgerAccount->code . ' - ' . $cat->ledgerAccount->displayName() : '-')
                        <tr wire:key="expense-cat-row-{{ $cat->id }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'" class="hover:bg-surface-soft/60">
                            <td class="td-secondary px-4 py-3 font-semibold text-text-secondary" data-label="{{ __('expenses.code') }}" dir="ltr">{{ $cat->code }}</td>
                            <td class="td-primary px-4 py-3 font-medium">
                                <div class="truncate text-text-primary font-semibold" title="{{ $cat->name_ar }}">{{ $cat->name_ar }}</div>
                                <div class="lg:hidden font-normal text-xs text-text-secondary truncate mt-0.5">
                                    <bdi dir="ltr" class="tabular-nums">{{ $cat->code }}</bdi> &middot; {{ $ledgerLabel }}
                                </div>
                            </td>
                            <td class="td-secondary px-4 py-3 text-text-secondary" data-label="{{ __('expenses.name_en') }}">{{ $cat->name_en ?: '-' }}</td>
                            <td class="td-secondary px-4 py-3 text-text-secondary" data-label="{{ __('expenses.ledger_account') }}">
                                {{ $ledgerLabel }}
                            </td>
                            <td class="td-end px-4 py-3">
                                <div class="inline-flex items-center gap-2">
                                    @if($cat->active)
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-success-bg text-success">
                                            {{ __('expenses.active') }}
                                        </span>
                                    @else
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-surface-soft text-text-secondary">
                                            {{ __('expenses.inactive') }}
                                        </span>
                                    @endif
                                    <x-row-details-toggle />
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-8 text-center text-text-muted">
                                {{ __('expenses.empty_categories') }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($categories->count() > 0 || $categories->currentPage() > 1)
            <div class="p-4 border-t border-border"><x-table-pagination :paginator="$categories" /></div>
        @endif
    </div>
</div>
