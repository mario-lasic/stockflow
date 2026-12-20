<?php

use App\Actions\Issues\CreateIssueDraft;
use App\Actions\Issues\UpdateIssueDraft;
use App\Enums\StockDocumentType;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Issue draft')] class extends Component {
    #[Locked]
    public ?int $issueId = null;

    #[Locked]
    public ?int $expectedVersion = null;

    #[Locked]
    public string $issueNumber = '';

    #[Locked]
    public array $lineKeys = [];

    #[Locked]
    public int $nextLineKey = 0;

    #[Locked]
    public array $unitReview = [];

    public string $warehouse_id = '';
    public string $reason = '';
    public string $external_reference = '';
    public string $productSearch = '';
    public array $lines = [];

    public function mount(?int $issueId = null): void
    {
        $this->issueId = $issueId;

        if ($issueId === null) {
            Gate::authorize('create', StockDocument::class);

            return;
        }

        $issue = $this->editableIssue();
        $this->expectedVersion = $issue->lock_version;
        $this->issueNumber = $issue->documentNumber();
        $this->warehouse_id = (string) $issue->warehouse_id;
        $this->reason = $issue->reason ?? '';
        $this->external_reference = $issue->external_reference ?? '';

        foreach ($issue->lines()->with('product')->orderBy('id')->get() as $line) {
            $key = $this->nextLineKey++;
            $unitChanged = $line->unit !== $line->product->unit;
            $this->lines[] = ['product_id' => (string) $line->product_id, 'quantity' => $unitChanged ? '' : $line->quantity];
            $this->lineKeys[] = $key;

            if ($unitChanged) {
                $this->unitReview[$key] = $line->quantity.' '.$line->unit->value;
            }
        }
    }

    public function hydrate(): void
    {
        $this->authorizeForm();
    }

    #[Computed]
    public function warehouses(): Collection
    {
        $this->authorizeForm();

        return Warehouse::query()
            ->visibleTo($this->actor())
            ->orderBy('code')
            ->get();
    }

    #[Computed]
    public function products(): Collection
    {
        $this->authorizeForm();
        Gate::authorize('viewAny', Product::class);

        $selectedIds = [];
        foreach ($this->lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $id = filter_var($line['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false) {
                $selectedIds[] = $id;
            }
        }

        $query = Product::query()->where('is_active', true);
        $term = trim($this->productSearch);
        if ($term !== '') {
            if (str_contains($term, "\0")) {
                $query->whereRaw('1 = 0');
            } else {
                $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->whereRaw("(sku ILIKE ? ESCAPE '!' OR name ILIKE ? ESCAPE '!')", [$pattern, $pattern]);
            }
        }

        // Retain already selected items, including archived ones, when searching.
        $selected = Product::query()->whereIn('id', $selectedIds)->get();

        return $query->orderBy('sku')->limit(50)->get()->merge($selected)->sortBy('sku')->values();
    }

    public function addLine(): void
    {
        $this->authorizeForm();
        $this->lines[] = ['product_id' => '', 'quantity' => ''];
        $this->lineKeys[] = $this->nextLineKey++;
        $this->resetValidation();
    }

    public function removeLine(int $index): void
    {
        $this->authorizeForm();
        if (! array_key_exists($index, $this->lineKeys) || ! array_key_exists($index, $this->lines)) {
            return;
        }

        unset($this->unitReview[$this->lineKeys[$index]]);
        array_splice($this->lines, $index, 1);
        array_splice($this->lineKeys, $index, 1);
        $this->resetValidation();
    }

    public function saveDraft(): void
    {
        $issue = $this->authorizeForm();

        $this->validate([
            'warehouse_id' => ['required', 'integer', 'min:1'],
        ]);

        $actor = $this->actor();
        $reference = $this->external_reference === '' ? null : $this->external_reference;

        if ($issue === null) {
            $saved = app(CreateIssueDraft::class)->handle(
                $actor,
                (int) $this->warehouse_id,
                $this->reason,
                $reference,
                $this->lines,
            );
        } else {
            abort_if($this->expectedVersion === null, 403);
            $saved = app(UpdateIssueDraft::class)->handle(
                $actor,
                $issue,
                $this->expectedVersion,
                (int) $this->warehouse_id,
                $this->reason,
                $reference,
                $this->lines,
            );
        }

        session()->flash('issue_status', $issue === null ? __('Issue draft created successfully.') : __('Issue draft updated successfully.'));
        $this->redirectRoute('issues.show', ['issueId' => $saved->id]);
    }

    private function actor(): User
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function authorizeForm(): ?StockDocument
    {
        if ($this->issueId === null) {
            Gate::authorize('create', StockDocument::class);

            return null;
        }

        return $this->editableIssue();
    }

    private function editableIssue(): StockDocument
    {
        Gate::authorize('viewAny', StockDocument::class);
        $issue = StockDocument::query()
            ->visibleTo($this->actor())
            ->where('type', StockDocumentType::Issue)
            ->whereKey($this->issueId)
            ->firstOrFail();

        Gate::authorize('update', $issue);

        return $issue;
    }
};
?>

<section class="w-full space-y-6">
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="$issueId === null ? route('issues.index') : route('issues.show', ['issueId' => $issueId])" wire:navigate>{{ __('Back') }}</flux:button>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:heading size="xl" level="1">{{ $issueId === null ? __('New issue') : __('Edit :number', ['number' => $issueNumber]) }}</flux:heading>
            <flux:subheading>{{ __('Saving a draft does not reserve stock. Availability is checked when posting.') }}</flux:subheading>
        </div>
        <flux:badge color="amber">{{ __('Draft') }}</flux:badge>
    </div>

    <form wire:submit="saveDraft" class="space-y-6">
        @error('lock_version')
            <div role="alert" class="space-y-3 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-800 dark:bg-red-950/30 dark:text-red-300">
                <p>{{ $message }}</p>
                @if ($issueId !== null)
                    <flux:button size="sm" :href="route('issues.edit', ['issueId' => $issueId])">{{ __('Reload draft (discard local changes)') }}</flux:button>
                @endif
            </div>
        @enderror
        @error('document')
            <div role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-800 dark:bg-red-950/30 dark:text-red-300">{{ $message }}</div>
        @enderror

        <div class="space-y-4 rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:heading size="lg">{{ __('Issue details') }}</flux:heading>
            <div class="grid gap-4 md:grid-cols-2">
                <flux:select wire:model="warehouse_id" :label="__('Warehouse')">
                    <flux:select.option value="">{{ __('Select warehouse') }}</flux:select.option>
                    @foreach ($this->warehouses as $warehouse)
                        <flux:select.option :value="$warehouse->id" :disabled="! $warehouse->is_active">{{ $warehouse->code }} — {{ $warehouse->name }}{{ $warehouse->is_active ? '' : ' (Inactive)' }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="external_reference" :label="__('External reference (optional)')" maxlength="255" :placeholder="__('Internal request reference')"/>
            </div>
            <flux:textarea wire:model="reason" :label="__('Reason')" maxlength="1000" rows="3" required/>
        </div>

        <div class="space-y-4 rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <flux:heading size="lg">{{ __('Items') }}</flux:heading>
                <flux:button type="button" size="sm" icon="plus" wire:click="addLine" wire:loading.attr="disabled" data-test="add-issue-line">{{ __('Add item') }}</flux:button>
            </div>
            @if ($lines !== [])
                <flux:input wire:model.live.debounce.300ms="productSearch" :label="__('Find products')" icon="magnifying-glass" :placeholder="__('Search by SKU or name')" :description="__('Shows up to 50 matching active products, plus selected items.')"/>
            @endif
            @error('lines')
                <flux:text class="!text-red-600 dark:!text-red-400">{{ $message }}</flux:text>
            @enderror
            @forelse ($lines as $index => $line)
                <div wire:key="issue-line-{{ $lineKeys[$index] ?? 'untracked-'.$index }}" class="grid items-start gap-3 rounded-lg border border-zinc-200 p-3 md:grid-cols-[minmax(0,1fr)_minmax(0,12rem)_auto] md:items-end dark:border-zinc-700">
                    <flux:select wire:model.live="lines.{{ $index }}.product_id" :label="__('Product')">
                        <flux:select.option value="">{{ __('Select product') }}</flux:select.option>
                        @foreach ($this->products as $product)
                            <flux:select.option :value="$product->id" :disabled="! $product->is_active">{{ $product->sku }} — {{ $product->name }} ({{ $product->unit->value }}){{ $product->is_active ? '' : ' (Archived)' }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="lines.{{ $index }}.quantity" :label="__('Quantity')" type="text" inputmode="decimal" :placeholder="__('0.000')"/>
                    <flux:button type="button" variant="ghost" icon="trash" wire:click="removeLine({{ (int) $index }})" wire:loading.attr="disabled" :aria-label="__('Remove item')" data-test="remove-issue-line-{{ $index }}">{{ __('Remove') }}</flux:button>
                    @if (isset($unitReview[$lineKeys[$index] ?? -1]))
                        <p class="text-sm text-amber-700 md:col-span-3 dark:text-amber-300">{{ __('The product unit changed since the previous save. Previous quantity: :quantity. Enter the reviewed quantity in the current unit.', ['quantity' => $unitReview[$lineKeys[$index]]]) }}</p>
                    @endif
                    @error('lines.'.$index)
                        <div class="md:col-span-3"><flux:text class="!text-red-600 dark:!text-red-400">{{ $message }}</flux:text></div>
                    @enderror
                </div>
            @empty
                <div class="rounded-lg border border-dashed border-zinc-300 p-8 text-center dark:border-zinc-700">
                    <flux:heading>{{ __('No items added') }}</flux:heading>
                    <flux:subheading>{{ __('Add products now or save an empty draft to complete later.') }}</flux:subheading>
                </div>
            @endforelse
            @if ($lines !== [])
                <flux:text>{{ __('Enter positive quantities with up to three decimals. Pieces must be whole numbers.') }}</flux:text>
            @endif
        </div>

        <div class="flex flex-wrap justify-end gap-3">
            <flux:button variant="ghost" :href="$issueId === null ? route('issues.index') : route('issues.show', ['issueId' => $issueId])" wire:navigate>{{ __('Cancel') }}</flux:button>
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" data-test="save-issue-draft">{{ __('Save draft') }}</flux:button>
        </div>
    </form>
</section>
