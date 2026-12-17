<flux:input wire:model="name" :label="__('Name')" maxlength="255" required/>
<flux:input wire:model="contact_name" :label="__('Contact name')" maxlength="255"/>
<div class="grid gap-4 sm:grid-cols-2">
    <flux:input type="email" wire:model="email" :label="__('Email')" maxlength="254"/>
    <flux:input type="tel" wire:model="phone" :label="__('Phone')" maxlength="50"/>
</div>
<flux:textarea wire:model="address" :label="__('Address')" rows="4"/>
