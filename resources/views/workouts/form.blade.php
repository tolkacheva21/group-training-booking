@php
    $canManage = auth()->user()->can('manage', App\Models\Workout::class);
    $currentTrainerId = old('trainer_id', $workout->trainer_id ?? auth()->id());
    $submittedInventory = (array) old('inventory', old('inventory_form') ? [] : $inventoryQuantities);
    $inventoryRows = $inventories
        ->filter(fn ($item) => array_key_exists($item->id, $submittedInventory))
        ->values()
        ->map(fn ($item, $key) => [
            'key' => $key,
            'inventoryId' => (string) $item->id,
            'quantity' => is_scalar($submittedInventory[$item->id]) ? $submittedInventory[$item->id] : '',
        ])->all();
@endphp

@if ($canManage && isset($workout))
    <p class="muted">
        Изменение тренера, зала или времени вернёт тренировку на подтверждение тренеру.
        Пока тренер не подтвердит, записаться на неё нельзя.
    </p>
@endif

@if ($canManage)
    <label for="trainer_id">Тренер</label>

    <select id="trainer_id" name="trainer_id" required>
        <option value="">Выберите тренера</option>

        @foreach ($trainers as $trainer)
            <option value="{{ $trainer->id }}"
                @selected($currentTrainerId == $trainer->id)>
                {{ $trainer->name }}
            </option>
        @endforeach
    </select>
@else
    {{-- Тренер создаёт и редактирует только собственные тренировки --}}
    <input type="hidden" name="trainer_id" value="{{ auth()->id() }}">

    <p class="muted">Тренер: {{ auth()->user()->name }}</p>
@endif

<label for="room_id">Зал</label>

<select id="room_id" name="room_id" required>
    <option value="">Выберите зал</option>

    @foreach ($rooms as $room)
        <option value="{{ $room->id }}"
            @selected(old('room_id', $workout->room_id ?? '') == $room->id)>
            Зал №{{ $room->number }} — {{ $room->capacity }} мест
        </option>
    @endforeach
</select>

<label for="workout_start">Дата и время начала</label>

<input
    id="workout_start"
    type="datetime-local"
    name="workout_start"
    required
    value="{{ old('workout_start', isset($workout) ? \App\Support\DisplayTime::toLocal($workout->workout_start)->format('Y-m-d\TH:i') : '') }}"
>

<label for="workout_end">Дата и время окончания</label>

<input
    id="workout_end"
    type="datetime-local"
    name="workout_end"
    required
    value="{{ old('workout_end', isset($workout) ? \App\Support\DisplayTime::toLocal($workout->workout_end)->format('Y-m-d\TH:i') : '') }}"
>

<label for="price">Стоимость, ₽</label>

<input
    id="price"
    type="number"
    name="price"
    min="0"
    step="0.01"
    value="{{ old('price', $workout->price ?? 0) }}"
>

<fieldset class="workout-inventory" x-data="{
    rows: @js($inventoryRows),
    nextKey: {{ count($inventoryRows) }},
    addRow() {
        this.rows.push({ key: this.nextKey++, inventoryId: '', quantity: '' });
        this.$nextTick(() => this.$refs.inventoryRows.lastElementChild.querySelector('select').focus());
    },
}">
    <legend>Инвентарь</legend>
    <input type="hidden" name="inventory_form" value="1">

    @if ($inventories->isEmpty())
        <p class="muted">Инвентарь пока не добавлен.</p>
    @else
        <div x-ref="inventoryRows">
            <template x-for="row in rows" :key="row.key">
                <div class="workout-inventory-row">
                    <div>
                        <label :for="'inventory-item-' + row.key">Вид инвентаря</label>
                        <select :id="'inventory-item-' + row.key" x-model="row.inventoryId" required>
                            <option value="" disabled>Выберите инвентарь</option>
                            @foreach ($inventories as $inventory)
                                <option value="{{ $inventory->id }}"
                                        :disabled="rows.some(item => item.key !== row.key && item.inventoryId === '{{ $inventory->id }}')">
                                    {{ $inventory->name }} — всего {{ $inventory->quantity }} шт.
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label :for="'inventory-quantity-' + row.key">Количество</label>
                        <input :id="'inventory-quantity-' + row.key"
                               :name="row.inventoryId ? 'inventory[' + row.inventoryId + ']' : null"
                               x-model="row.quantity"
                               type="number"
                               min="1"
                               step="1"
                               required>
                    </div>

                    <button type="button" class="button-danger"
                            x-on:click="rows = rows.filter(item => item.key !== row.key)">
                        Убрать
                    </button>
                </div>
            </template>
        </div>

        <button type="button" x-on:click="addRow()" :disabled="rows.length >= {{ $inventories->count() }}">
            Добавить инвентарь
        </button>
    @endif
</fieldset>

<div class="form-actions">
    <button type="submit">Сохранить</button>

    <a class="button" href="{{ route('workouts.index') }}">
        Отмена
    </a>
</div>
