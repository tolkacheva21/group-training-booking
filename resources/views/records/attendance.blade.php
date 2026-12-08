@php
    $hasAttendanceControls = auth()->user()->can('viewAttendanceControls', $record);
    $canMark = $hasAttendanceControls && auth()->user()->can('markAttendance', $record);
@endphp

@if ($hasAttendanceControls || ($showAttendanceStatus ?? false))
    <p>{{ match ($record->attendance) {
        'present' => 'Отмечено: пришёл',
        'absent' => 'Отмечено: не явился',
        default => 'Без отметки',
    } }}</p>
@endif

@if ($hasAttendanceControls)
    <form method="POST" action="{{ route('records.attendance', $record) }}"
          aria-label="Посещаемость участника {{ $record->user->name }}">
        @csrf
        @method('PATCH')
        <button type="submit" name="attendance" value="present" @disabled(! $canMark || $record->attendance === 'present')>Пришёл</button>
        <button type="submit" name="attendance" value="absent" @disabled(! $canMark || $record->attendance === 'absent')>Не явился</button>
        @if ($record->attendance !== null)
            <button type="submit" name="attendance" value="" @disabled(! $canMark)>Снять отметку</button>
        @endif
    </form>

    @unless ($canMark)
        <p class="muted">Отметить посещаемость можно с начала тренировки.</p>
    @endunless
@endif
