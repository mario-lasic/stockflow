<?php

use App\Actions\Documents\ReverseStockDocument;
use App\Actions\Issues\DeleteIssueDraft;
use App\Actions\Issues\PostIssue;
use App\Enums\StockDocumentType;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Issue details')] class extends Component {
    #[Locked]
    public int $issueId;

    #[Locked]
    public int $expectedVersion;

    public string $reversalReason = '';

    public function mount(int $issueId): void
    {
        $this->issueId = $issueId;
        $this->expectedVersion = $this->issue->lock_version;
    }

    public function hydrate(): void
    {
        Gate::authorize('view', $this->issue);
    }

    #[Computed]
    public function issue(): StockDocument
    {
        Gate::authorize('viewAny', StockDocument::class);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $issue = StockDocument::query()
            ->visibleTo($actor)
            ->where('type', StockDocumentType::Issue)
            ->with(['warehouse', 'creator', 'poster', 'reversal.actor', 'lines' => fn ($query) => $query->orderBy('id'), 'lines.product'])
            ->whereKey($this->issueId)
            ->firstOrFail();

        Gate::authorize('view', $issue);

        return $issue;
    }

    /** @return Collection<int, StockMovement> */
    #[Computed]
    public function movements(): Collection
    {
        $issue = $this->issue;
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return StockMovement::query()
            ->where('stock_document_id', $issue->id)
            ->where('warehouse_id', $issue->warehouse_id)
            ->whereIn('warehouse_id', Warehouse::query()->visibleTo($actor)->select('warehouses.id'))
            ->with(['line', 'actor'])
            ->orderBy('id')
            ->get();
    }

    public function postIssue(): void
    {
        $issue = $this->issue;
        Gate::authorize('post', $issue);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $this->resetErrorBag();

        app(PostIssue::class)->handle($actor, $issue, $this->expectedVersion);

        session()->flash('issue_status', __('Issue posted successfully. Stock has been updated.'));
        $this->redirectRoute('issues.show', ['issueId' => $issue->id]);
    }

    public function reverseDocument(): void
    {
        $issue = $this->issue;
        Gate::authorize('reverse', $issue);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $this->resetErrorBag();

        app(ReverseStockDocument::class)->handle($actor, $issue, $this->expectedVersion, $this->reversalReason);

        session()->flash('issue_status', __('Issue reversed successfully. Stock has been updated.'));
        $this->redirectRoute('issues.show', ['issueId' => $issue->id]);
    }

    public function deleteDraft(): void
    {
        $issue = $this->issue;
        Gate::authorize('delete', $issue);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $this->resetErrorBag();

        app(DeleteIssueDraft::class)->handle($actor, $issue, $this->expectedVersion);

        session()->flash('issue_status', __('Issue draft deleted successfully.'));
        $this->redirectRoute('issues.index');
    }
};
?>

<section class="w-full space-y-6">
    @php
        $issue = $this->issue;
        $draft = $issue->status === \App\Enums\StockDocumentStatus::Draft;
    @endphp
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('issues.index')" wire:navigate>{{ __('Back to issues') }}</flux:button>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="space-y-2">
            <div class="flex flex-wrap items-center gap-3">
                <flux:heading size="xl" level="1" id="original-document">{{ $issue->documentNumber() }}</flux:heading>
                <flux:badge :color="match ($issue->status->value) { 'posted' => 'green', 'reversed' => 'zinc', default => 'amber' }">{{ __(ucfirst($issue->status->value)) }}</flux:badge>
            </div>
            @if ($draft)
                <flux:subheading>{{ __('This draft has not reserved or changed stock on hand.') }}</flux:subheading>
            @endif
        </div>
        <div class="flex flex-wrap gap-2">
            @can('update', $issue)
                <flux:button icon="pencil-square" :href="route('issues.edit', ['issueId' => $issue->id])" data-test="edit-issue" wire:navigate>{{ __('Edit draft') }}</flux:button>
            @endcan
            @can('delete', $issue)
                <flux:button variant="danger" wire:click="deleteDraft" wire:confirm="{{ __('Delete this issue draft and all of its items?') }}" wire:loading.attr="disabled" data-test="delete-issue">{{ __('Delete draft') }}</flux:button>
            @endcan
            @if ($draft)
                @can('post', $issue)
                    <flux:button variant="primary" icon="check-circle" wire:click="postIssue" wire:confirm="{{ __('Post this issue and decrease stock? Posted issues cannot be edited or deleted.') }}" wire:loading.attr="disabled" data-test="post-issue">{{ __('Post issue') }}</flux:button>
                @endcan
            @else
                <flux:button icon="clipboard-document-list" :href="route('inventory.index', ['warehouse' => $issue->warehouse_id])" wire:navigate>{{ __('View inventory') }}</flux:button>
            @endif
        </div>
    </div>

    @if (session('issue_status'))
        <div role="status" class="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-800 dark:bg-green-950/30 dark:text-green-300">{{ session('issue_status') }}</div>
    @endif
    @if ($errors->any())
        <div role="alert" data-test="issue-action-errors" class="space-y-3 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-800 dark:bg-red-950/30 dark:text-red-300">
            <p class="font-medium">{{ __('The action could not be completed.') }}</p>
            @php
                $postingLines = $issue->lines->sortBy('product_id')->values();
            @endphp
            <ul class="list-disc space-y-1 pl-5">
                @foreach ($errors->getMessages() as $field => $messages)
                    @php
                        $errorLine = null;
                        if (preg_match('/^lines\.(\d+)\./', $field, $matches) === 1) {
                            $errorLine = $postingLines->get((int) $matches[1]);
                        }
                    @endphp
                    @foreach ($messages as $message)
                        <li>
                            @if ($errorLine !== null)
                                <span class="font-mono font-medium">{{ $errorLine->product->sku }}:</span>
                            @endif
                            {{ $message }}
                        </li>
                    @endforeach
                @endforeach
            </ul>
            @if ($errors->has('lock_version') || $errors->has('document'))
                <flux:button size="sm" :href="route('issues.show', ['issueId' => $issue->id])">{{ __('Reload issue') }}</flux:button>
            @endif
        </div>
    @endif

    <div class="space-y-4 rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <flux:heading size="lg">{{ __('Issue details') }}</flux:heading>
        <dl class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
            <div>
                <dt class="text-sm text-zinc-500">{{ __('Warehouse') }}</dt>
                <dd class="font-medium">{{ $draft ? $issue->warehouse->name : $issue->warehouse_name_snapshot }}</dd>
                <dd class="font-mono text-xs text-zinc-500">{{ $draft ? $issue->warehouse->code : $issue->warehouse_code_snapshot }}</dd>
                @if ($draft && ! $issue->warehouse->is_active)
                    <flux:badge size="sm" color="zinc">{{ __('Inactive') }}</flux:badge>
                @endif
            </div>
            <div><dt class="text-sm text-zinc-500">{{ __('External reference') }}</dt><dd class="break-words">{{ $issue->external_reference ?? '—' }}</dd></div>
            <div><dt class="text-sm text-zinc-500">{{ __('Created by') }}</dt><dd>{{ $issue->creator->name }}</dd></div>
            <div><dt class="text-sm text-zinc-500">{{ __('Created at') }}</dt><dd>{{ $issue->created_at?->format('Y-m-d H:i') ?? '—' }}</dd></div>
            @if (! $draft)
                <div><dt class="text-sm text-zinc-500">{{ __('Posted by') }}</dt><dd>{{ $issue->poster?->name ?? '—' }}</dd></div>
                <div><dt class="text-sm text-zinc-500">{{ __('Posted at') }}</dt><dd>{{ $issue->posted_at?->format('Y-m-d H:i') ?? '—' }}</dd></div>
            @endif
            <div class="sm:col-span-2 lg:col-span-3">
                <dt class="text-sm text-zinc-500">{{ __('Reason') }}</dt>
                <dd class="whitespace-pre-wrap break-words">{{ $issue->reason }}</dd>
            </div>
        </dl>
    </div>

    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex items-center justify-between gap-3 border-b border-zinc-200 p-4 sm:p-6 dark:border-zinc-700">
            <flux:heading size="lg">{{ __('Items') }}</flux:heading>
            <flux:text>{{ trans_choice(':count item|:count items', $issue->lines->count(), ['count' => $issue->lines->count()]) }}</flux:text>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-zinc-200 bg-zinc-50 text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-zinc-400">
                    <tr>
                        <th scope="col" class="px-4 py-3 font-medium sm:px-6">{{ __('SKU') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Product') }}</th>
                        <th scope="col" class="px-4 py-3 text-right font-medium">{{ __('Quantity') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium sm:px-6">{{ __('Unit') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($issue->lines as $line)
                        <tr wire:key="issue-detail-line-{{ $line->id }}">
                            <td class="whitespace-nowrap px-4 py-4 font-mono sm:px-6">{{ $draft ? $line->product->sku : ($line->product_sku_snapshot ?? '—') }}</td>
                            <td class="px-4 py-4">
                                {{ $draft ? $line->product->name : ($line->product_name_snapshot ?? '—') }}
                                @if ($draft && ! $line->product->is_active)
                                    <flux:badge size="sm" color="zinc">{{ __('Archived') }}</flux:badge>
                                @endif
                                @if ($draft && $line->unit !== $line->product->unit)
                                    <div class="mt-1 text-xs text-amber-700 dark:text-amber-300">{{ __('Current product unit changed; review this quantity before saving.') }}</div>
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-4 py-4 text-right font-medium tabular-nums">{{ $line->quantity }}</td>
                            <td class="px-4 py-4 sm:px-6">{{ $line->unit->value }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">{{ __('No items in this issue.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @include('partials.stock-document-reversal', ['document' => $issue])

    @if (! $draft)
        @php
            $documentMovements = $this->movements;
            $visibleMovementsById = $documentMovements->keyBy('id');
            $compensationsByOriginal = $documentMovements->whereNotNull('reverses_movement_id')->keyBy('reverses_movement_id');
        @endphp
        <div data-test="issue-stock-movements" class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200 p-4 sm:p-6 dark:border-zinc-700">
                <flux:heading size="lg">{{ __('Stock movements') }}</flux:heading>
                <flux:text>{{ trans_choice(':count movement|:count movements', $documentMovements->count(), ['count' => $documentMovements->count()]) }}</flux:text>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-zinc-200 bg-zinc-50 text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-zinc-400">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-medium sm:px-6">{{ __('Product') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ __('Type') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ __('Quantity change') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ __('Recorded by') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium sm:px-6">{{ __('Recorded at') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                        @forelse ($documentMovements as $movement)
                            <tr id="movement-{{ $movement->id }}" wire:key="issue-movement-{{ $movement->id }}" data-test="issue-movement-{{ $movement->id }}">
                                <td class="px-4 py-4 sm:px-6">
                                    <div class="font-medium">{{ $movement->line->product_name_snapshot ?? '—' }}</div>
                                    <div class="font-mono text-xs text-zinc-500">{{ $movement->line->product_sku_snapshot ?? '—' }}</div>
                                </td>
                                <td class="px-4 py-4">
                                    <div>{{ __(ucfirst($movement->type->value)) }}</div>
                                    @if ($movement->reverses_movement_id !== null && $visibleMovementsById->has($movement->reverses_movement_id))
                                        <a href="#movement-{{ $movement->reverses_movement_id }}" data-test="original-movement-link-{{ $movement->id }}" class="mt-1 block text-xs text-zinc-500 underline dark:text-zinc-400">{{ __('Reverses movement #:id', ['id' => $movement->reverses_movement_id]) }}</a>
                                    @elseif ($compensationsByOriginal->has($movement->id))
                                        <a href="#movement-{{ $compensationsByOriginal->get($movement->id)->id }}" data-test="compensation-movement-link-{{ $movement->id }}" class="mt-1 block text-xs text-zinc-500 underline dark:text-zinc-400">{{ __('Compensated by movement #:id', ['id' => $compensationsByOriginal->get($movement->id)->id]) }}</a>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-4 py-4 text-right font-medium tabular-nums">
                                    <span class="{{ str_starts_with($movement->quantity_delta, '-') ? 'text-red-700 dark:text-red-400' : 'text-green-700 dark:text-green-400' }}">{{ str_starts_with($movement->quantity_delta, '-') ? $movement->quantity_delta : '+'.$movement->quantity_delta }}</span>
                                    <span class="text-zinc-500">{{ $movement->unit->value }}</span>
                                </td>
                                <td class="px-4 py-4">{{ $movement->actor->name }}</td>
                                <td class="whitespace-nowrap px-4 py-4 sm:px-6">{{ $movement->occurred_at->format('Y-m-d H:i:s') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-6 py-10 text-center text-zinc-500">{{ __('No stock movements recorded for this issue.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</section>
