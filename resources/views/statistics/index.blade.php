@extends('app')

@section('content')
    <div class="card">
        <h1>Статистика тренировок</h1>

        <form method="GET" action="{{ route('statistics.index') }}" class="actions">
            <label for="statistics-month">Месяц тренировок</label>
            <div>
                <input id="statistics-month" type="month" name="month" value="{{ $month }}" required>
            </div>
            <button type="submit">Показать</button>
        </form>

        <p class="muted">
            По датам подтверждённых тренировок. В числе заявок учитываются и отменённые, и отклонённые.
            Посещения и неявки считаются по отметкам тренеров.
        </p>

        <dl class="details">
            <dt>Подано заявок</dt>
            <dd>{{ $totals->bookings }}</dd>
            <dt>Записалось посетителей</dt>
            <dd>{{ $totals->visitors }}</dd>
            <dt>Заявок в среднем на тренировку</dt>
            <dd>{{ number_format($average, 1, ',', ' ') }}</dd>
            <dt>Посетителей в среднем за месяц, за 12 предыдущих месяцев</dt>
            <dd>{{ number_format($averageMonthlyVisitors, 1, ',', ' ') }}</dd>
            <dt>Записей отменили сами посетители</dt>
            <dd>{{ $totals->cancellations }}</dd>
            <dt>Посетителей отменили запись</dt>
            <dd>{{ $totals->cancelling_visitors }}</dd>
            <dt>Посещений</dt>
            <dd>{{ $totals->attended }}</dd>
            <dt>Неявок</dt>
            <dd>{{ $totals->no_shows }}</dd>
        </dl>

        <h2>Записи по тренерам</h2>
        @if ($trainers->isEmpty())
            <p class="muted">За выбранный месяц заявок пока нет.</p>
        @else
            <table>
                <thead>
                    <tr><th scope="col">Тренер</th><th scope="col">Заявки</th></tr>
                </thead>
                <tbody>
                    @foreach ($trainers as $trainer)
                        <tr><td>{{ $trainer->name }}</td><td>{{ $trainer->bookings }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
@endsection
