@if ($document->status === \App\Enums\StockDocumentStatus::Posted)
    @can('reverse', $document)
        <div data-test="reversal-form" class="space-y-4 rounded-xl border border-red-200 bg-white p-4 sm:p-6 dark:border-red-900 dark:bg-zinc-900">
            <div class="space-y-1">
                <flux:heading size="lg">{{ __('Reverse document') }}</flux:heading>
                <flux:text>{{ __('Reversing this document compensates every original stock movement. The original items and posting history remain unchanged.') }}</flux:text>
            </div>

            <flux:textarea wire:model="reversalReason" :label="__('Reversal reason')" :placeholder="__('Explain why this document must be reversed')" rows="3" maxlength="1000" data-test="reversal-reason"/>
            <div class="flex justify-end">
                <flux:button type="button" variant="danger" wire:click="reverseDocument" wire:confirm="{{ __('Reverse the entire document? This creates compensating stock movements and cannot be undone.') }}" wire:loading.attr="disabled" data-test="reverse-document">{{ __('Reverse document') }}</flux:button>
            </div>
        </div>
    @endcan
@elseif ($document->status === \App\Enums\StockDocumentStatus::Reversed && $document->reversal !== null)
    <div id="document-reversal" data-test="document-reversal-details" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:heading size="lg">{{ __('Reversal record #:id', ['id' => $document->reversal->id]) }}</flux:heading>
            <flux:badge color="zinc">{{ __('Reversed') }}</flux:badge>
        </div>
        <dl class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
            <div>
                <dt class="text-sm text-zinc-500">{{ __('Original document') }}</dt>
                <dd><a href="#original-document" class="font-mono font-medium underline">{{ $document->documentNumber() }}</a></dd>
            </div>
            <div>
                <dt class="text-sm text-zinc-500">{{ __('Reversed by') }}</dt>
                <dd>{{ $document->reversal->actor->name }}</dd>
            </div>
            <div>
                <dt class="text-sm text-zinc-500">{{ __('Reversed at') }}</dt>
                <dd>{{ $document->reversal->occurred_at->format('Y-m-d H:i:s') }}</dd>
            </div>
            <div class="sm:col-span-2 lg:col-span-3">
                <dt class="text-sm text-zinc-500">{{ __('Reversal reason') }}</dt>
                <dd class="whitespace-pre-wrap break-words">{{ $document->reversal->reason }}</dd>
            </div>
        </dl>
    </div>
@endif
