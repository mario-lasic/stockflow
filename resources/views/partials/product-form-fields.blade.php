<flux:input wire:model="name" :label="__('Name')" maxlength="255" required/>
<flux:select wire:model="category_id" :label="__('Category')" required>
    <flux:select.option value="">{{ __('Select a category') }}</flux:select.option>
    @foreach ($this->categories as $category)
        <flux:select.option :value="(string) $category->id">{{ $category->name }}</flux:select.option>
    @endforeach
</flux:select>
<flux:select wire:model="unit" :label="__('Base unit')" required>
    <flux:select.option value="">{{ __('Select a unit') }}</flux:select.option>
    <flux:select.option value="pcs">{{ __('Piece (pcs)') }}</flux:select.option>
    <flux:select.option value="kg">{{ __('Kilogram (kg)') }}</flux:select.option>
    <flux:select.option value="m">{{ __('Meter (m)') }}</flux:select.option>
    <flux:select.option value="l">{{ __('Liter (l)') }}</flux:select.option>
</flux:select>
<flux:textarea wire:model="description" :label="__('Description')" rows="4"/>
