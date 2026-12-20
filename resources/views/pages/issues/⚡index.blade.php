<?php

use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Models\StockDocument;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Issues')] class extends Component {
    use WithPagination;

    public string $search = '';
    public string $statusFilter = 'all';

    public function mount(): void
    {
        Gate::authorize('viewAny', StockDocument::class);
    }

    public function hydrate(): void
    {
        Gate::authorize('viewAny', StockDocument::class);
    }

    #[Computed]
    public function issues(): LengthAwarePaginator
    {
        Gate::authorize('viewAny', StockDocument::class);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $query = StockDocument::query()
            ->visibleTo($actor)
            ->where('type', StockDocumentType::Issue)
            ->with(['warehouse', 'creator'])
            ->withCount('lines');

        $term = trim($this->search);
        if ($term !== '') {
            if (str_contains($term, "\0")) {
                $query->whereRaw('1 = 0');
            } else {
                $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->where(function ($query) use ($pattern): void {
                    $query->whereRaw("('ISS-' || lpad(id::text, greatest(6, length(id::text)), '0')) ILIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("external_reference ILIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("reason ILIKE ? ESCAPE '!'", [$pattern]);
                });
            }
        }

        if ($this->statusFilter !== 'all') {
            $status = StockDocumentStatus::tryFrom($this->statusFilter);
            if ($status === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('status', $status);
            }
        }

        return $query->orderByDesc('id')->paginate(15);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        Gate::authorize('viewAny', StockDocument::class);
        $this->reset('search', 'statusFilter');
        $this->resetPage();
    }
};
?>

<section class="w-full space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Issues') }}</flux:heading>
            <flux:subheading>{{ __('Stock issues for your accessible warehouses.') }}</flux:subheading>
        </div>
        @can('create', \App\Models\StockDocument::class)
            <flux:button variant="primary" icon="plus" :href="route('issues.create')" data-test="create-issue" wire:navigate>{{ __('New issue') }}</flux:button>
        @endcan
    </div>

    @if (session('issue_status'))
        <div role="status" class="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-800 dark:bg-green-950/30 dark:text-green-300">{{ session('issue_status') }}</div>
    @endif

    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <div class="grid gap-3 border-b border-zinc-200 p-4 sm:p-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_auto] lg:items-end dark:border-zinc-700">
            <flux:input wire:model.live.debounce.300ms="search" :label="__('Search')" icon="magnifying-glass" :placeholder="__('Issue number, reference or reason')"/>
            <flux:select wire:model.live="statusFilter" :label="__('Status')">
                <flux:select.option value="all">{{ __('All statuses') }}</flux:select.option>
                <flux:select.option value="draft">{{ __('Draft') }}</flux:select.option>
                <flux:select.option value="posted">{{ __('Posted') }}</flux:select.option>
                <flux:select.option value="reversed">{{ __('Reversed') }}</flux:select.option>
            </flux:select>
            <flux:button variant="ghost" wire:click="clearFilters" wire:loading.attr="disabled">{{ __('Clear filters') }}</flux:button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-zinc-200 bg-zinc-50 text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-zinc-400">
                    <tr>
                        <th scope="col" class="px-4 py-3 font-medium sm:px-6">{{ __('Issue') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Warehouse') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Reason') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Items') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Created by') }}</th>
                        <th scope="col" class="px-4 py-3 text-right font-medium sm:px-6">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($this->issues as $issue)
                        <tr wire:key="issue-{{ $issue->id }}" data-test="issue-{{ $issue->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/40">
                            <td class="whitespace-nowrap px-4 py-4 sm:px-6">
                                <a class="font-mono font-medium hover:underline" href="{{ route('issues.show', ['issueId' => $issue->id]) }}" wire:navigate>{{ $issue->documentNumber() }}</a>
                                @if ($issue->external_reference !== null)
                                    <div class="mt-1 max-w-48 truncate text-xs text-zinc-500" title="{{ $issue->external_reference }}">{{ $issue->external_reference }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-4">
                                {{ $issue->status === \App\Enums\StockDocumentStatus::Draft ? $issue->warehouse->name : $issue->warehouse_name_snapshot }}
                            </td>
                            <td class="px-4 py-4"><div class="max-w-56 truncate" title="{{ $issue->reason }}">{{ $issue->reason }}</div></td>
                            <td class="px-4 py-4"><flux:badge size="sm" :color="match ($issue->status->value) { 'posted' => 'green', 'reversed' => 'zinc', default => 'amber' }">{{ __(ucfirst($issue->status->value)) }}</flux:badge></td>
                            <td class="px-4 py-4 tabular-nums">{{ $issue->lines_count }}</td>
                            <td class="px-4 py-4">{{ $issue->creator->name }}</td>
                            <td class="px-4 py-4 text-right sm:px-6">
                                <flux:button size="sm" variant="ghost" :href="route('issues.show', ['issueId' => $issue->id])" wire:navigate>{{ __('View') }}</flux:button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-6 py-12 text-center"><flux:heading>{{ __('No issues found') }}</flux:heading><flux:subheading>{{ trim($search) !== '' || $statusFilter !== 'all' ? __('No issues match your filters.') : __('There are no issues in your accessible warehouses.') }}</flux:subheading></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($this->issues->hasPages())
            <div class="border-t border-zinc-200 p-4 dark:border-zinc-700">{{ $this->issues->links() }}</div>
        @endif
    </div>
</section>
