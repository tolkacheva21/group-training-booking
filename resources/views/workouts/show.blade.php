@extends('app')

@section('content')
    <div class="card">
        <div class="top-line">
            <h1>Тренировка №{{ $workout->id }} — йога</h1>

            @can('update', $workout)
                <a class="button button-edit"
                   href="{{ route('workouts.edit', $workout) }}">
                    Изменить
                </a>
            @endcan
        </div>

        <p>
            Статус:
            <span @class(['badge', 'badge-rejected' => $workout->isRejected(), 'badge-pending' => $workout->needsApproval()])>
                {{ $workout->statusLabel() }}
            </span>
        </p>

        @if ($workout->needsApproval() && auth()->user()->can('approve', $workout))
            <div class="flash">
                Тренировку назначил менеджер. Подтвердите её, чтобы открыть запись,
                или отклоните, если время не подходит.

                <div class="actions" style="margin-top: 12px;">
                    <form class="inline"
                          action="{{ route('workouts.approve', $workout) }}"
                          method="POST">
                        @csrf
                        @method('PATCH')

                        <button type="submit">Подтвердить тренировку</button>
                    </form>

                    <form class="inline"
                          action="{{ route('workouts.reject', $workout) }}"
                          method="POST">
                        @csrf
                        @method('PATCH')

                        <button class="button-danger"
                                type="submit"
                                onclick="return confirm('Отклонить тренировку?')">
                            Отклонить тренировку
                        </button>
                    </form>
                </div>
            </div>
        @endif

        <p>Тренер: {{ $workout->trainer->name }}</p>

        <p>Зал: №{{ $workout->room->number }}</p>

        <p>Стоимость: {{ number_format((float) $workout->price, 2, ',', ' ') }} ₽</p>

        @if ($workout->inventories->isEmpty())
            <p>Инвентарь: не нужен</p>
        @else
            <p>Инвентарь:</p>
            <ul class="inventory-usage">
                @foreach ($workout->inventories as $inventory)
                    <li>{{ $inventory->name }} — {{ $inventory->pivot->quantity }} шт.</li>
                @endforeach
            </ul>
        @endif

        <p>
            Начало:
            {{ \App\Support\DisplayTime::toLocal($workout->workout_start)->format('d.m.Y H:i') }}
        </p>

        <p>
            Окончание:
            {{ \App\Support\DisplayTime::toLocal($workout->workout_end)->format('d.m.Y H:i') }}
        </p>

        <p>
            Подтверждено:
            {{ $workout->current_participants }}
            / {{ $workout->room->capacity }}
        </p>

        <h2>Записи на тренировку</h2>

        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>Пользователь</th>
                        <th>E-mail</th>
                        <th>Телефон</th>
                        <th>Статус</th>
                        <th>Оплата</th>
                        <th>Посещаемость</th>
                        <th>Действие</th>
                    </tr>
                </thead>

                <tbody>
                    @forelse ($workout->records as $record)
                        <tr>
                            <td>{{ $record->user->name }}</td>

                            <td>{{ $record->user->email }}</td>

                            <td>{{ $record->user->phone_number }}</td>

                            <td>{{ $record->status->title }}</td>

                            <td>{{ $record->paymentLabel() }}</td>

                            <td>
                                @include('records.attendance', ['showAttendanceStatus' => true])
                            </td>

                            <td>
                                <a class="button"
                                   href="{{ route('records.show', $record) }}">
                                    Открыть запись
                                </a>

                                @can('confirm', $record)
                                    <form class="inline"
                                          action="{{ route('records.confirm', $record) }}"
                                          method="POST">
                                        @csrf
                                        @method('PATCH')

                                        <button type="submit">Подтвердить</button>
                                    </form>
                                @endcan

                                @can('reject', $record)
                                    <form class="inline"
                                          action="{{ route('records.reject', $record) }}"
                                          method="POST">
                                        @csrf
                                        @method('PATCH')

                                        <button class="button-danger"
                                                type="submit"
                                                onclick="return confirm('Отклонить запись?')">
                                            Отклонить
                                        </button>
                                    </form>
                                @endcan
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7">
                                На тренировку пока никто не записан.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="form-actions">
            <a class="button" href="{{ route('workouts.index') }}">
                К списку тренировок
            </a>
        </div>
    </div>
@endsection
