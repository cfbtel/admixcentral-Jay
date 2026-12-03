@php
    $input = 'mt-1 block w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm';
    $label = 'block text-sm font-medium text-gray-700 dark:text-gray-300';
@endphp
<label class="{{ $label }}">Name<input name="name" value="{{ $cluster?->name ?? old('name') }}" placeholder="HQ firewalls" maxlength="80" class="{{ $input }}" required></label>
<label class="{{ $label }}">Primary (normally the CARP MASTER)
    <select name="primary" class="{{ $input }}" required>
        @foreach($options as $f)<option value="{{ $f->id }}" @selected((int) $primaryId === (int) $f->id)>{{ $f->name }}</option>@endforeach
    </select>
</label>
<fieldset>
    <legend class="{{ $label }}">Secondary node(s)</legend>
    <div class="mt-1 space-y-1">
        @foreach($options as $f)
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="secondaries[]" value="{{ $f->id }}" @checked(in_array((int) $f->id, $secondaryIds, true)) class="rounded border-gray-300 dark:border-gray-700 dark:bg-gray-900"> {{ $f->name }}</label>
        @endforeach
    </div>
    <p class="mt-1 text-xs text-gray-500">Only pfSense firewalls of this company that aren't in another pair are listed.</p>
</fieldset>
