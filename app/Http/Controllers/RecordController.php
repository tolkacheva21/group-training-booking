<?php

namespace App\Http\Controllers;

use App\Enums\PaymentStatus;
use App\Models\Record;
use App\Models\Status;
use App\Models\User;
use App\Models\Workout;
use App\Services\BookingService;
use App\Services\PaymentSimulator;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RecordController extends Controller
{
    public function __construct(
        private readonly BookingService $bookings,
        private readonly PaymentSimulator $payments,
    ) {}

    /**
     * Список записей. Посетитель сразу видит доступные тренировки и свои записи,
     * администратор и менеджер — все записи пользователей.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $canBook = $user->can('book', Record::class);

        $records = Record::with(['user', 'status', 'workout.trainer', 'workout.room'])
            ->when(
                $user->role?->name === 'trainer',
                fn ($query) => $query->whereHas(
                    'workout',
                    fn ($workoutQuery) => $workoutQuery->where('trainer_id', $user->id)
                ),
                fn ($query) => $query->when(
                    Gate::denies('viewAll', Record::class),
                    fn ($query) => $query->where('user_id', $user->id)
                )
            )
            ->latest('id')
            ->get();

        $filters = [];
        $trainers = collect();
        $workouts = collect();

        if ($canBook) {
            $filters = $request->validate([
                'trainer_id' => ['nullable', 'integer', 'exists:users,id'],
                'date_from' => ['nullable', 'date_format:Y-m-d'],
                'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
                'price_min' => ['nullable', 'numeric', 'min:0'],
                'price_max' => ['nullable', 'numeric', 'min:0', ...($request->filled('price_min') ? ['gte:price_min'] : [])],
            ], [], [
                'trainer_id' => 'тренер',
                'date_from' => 'дата начала поиска',
                'date_to' => 'дата окончания поиска',
                'price_min' => 'минимальная цена',
                'price_max' => 'максимальная цена',
            ]);

            $available = Workout::query()->approved()->notCancelled()->where('workout_start', '>', now());
            $trainers = User::whereIn('id', (clone $available)->select('trainer_id'))->orderBy('name')->get();

            $workouts = $available->with(['trainer', 'room'])
                ->withCount('bookedRecords as booked_count')
                ->when(isset($filters['trainer_id']), fn ($query) => $query->where('trainer_id', $filters['trainer_id']))
                ->when(isset($filters['date_from']), fn ($query) => $query->where('workout_start', '>=', DisplayTime::toUtc($filters['date_from'])))
                ->when(isset($filters['date_to']), fn ($query) => $query->where('workout_start', '<', CarbonImmutable::parse($filters['date_to'], DisplayTime::timezone())->addDay()->utc()))
                ->when(isset($filters['price_min']), fn ($query) => $query->where('price', '>=', $filters['price_min']))
                ->when(isset($filters['price_max']), fn ($query) => $query->where('price', '<=', $filters['price_max']))
                ->orderBy('workout_start')
                ->get();
        }

        // Для каждой тренировки — запись текущего пользователя, чтобы показать статус
        $userRecords = $records
            ->where('user_id', $user->id)
            ->filter(fn (Record $record) => $record->reservesSeat())
            ->keyBy('workout_id');

        return view('records.index', compact('records', 'workouts', 'userRecords', 'canBook', 'filters', 'trainers'));
    }

    /**
     * Отдельная форма создания записи больше не нужна: запись выполняется
     * кнопкой «Записаться» напротив тренировки в списке.
     */
    public function create(): RedirectResponse
    {
        Gate::authorize('book', Record::class);

        return redirect()->route('records.index');
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('book', Record::class);

        $data = $request->validate([
            'workout_id' => ['required', 'integer', 'exists:workouts,id'],
        ], [
            'workout_id.required' => 'Выберите тренировку.',
            'workout_id.exists' => 'Тренировка не найдена.',
        ]);

        $record = $this->bookings->book($request->user(), (int) $data['workout_id']);

        return redirect()
            ->route('records.show', $record)
            ->with('success', 'Вы записаны на тренировку. Осталось оплатить участие.');
    }

    public function show(Record $record): View
    {
        Gate::authorize('view', $record);

        $record->load(['user', 'status', 'workout.trainer', 'workout.room']);

        return view('records.show', compact('record'));
    }

    /**
     * Имитация успешной оплаты записи.
     */
    public function pay(Record $record): RedirectResponse
    {
        Gate::authorize('pay', $record);

        $this->payments->pay($record);

        return back()->with('success', 'Оплата прошла успешно. Запись оплачена.');
    }

    /**
     * Менеджер подтверждает запись, если в зале остались места.
     */
    public function confirm(Record $record): RedirectResponse
    {
        Gate::authorize('confirm', $record);

        DB::transaction(function () use ($record) {
            $workout = Workout::with('room')->lockForUpdate()->findOrFail($record->workout_id);
            $record = Record::with('status')->lockForUpdate()->findOrFail($record->id);

            if (! $record->hasStatus(Status::Pending)) {
                throw ValidationException::withMessages([
                    'record' => 'Подтвердить можно только неподтверждённую запись.',
                ]);
            }

            if ($workout->workout_end->lessThanOrEqualTo(now())) {
                throw ValidationException::withMessages([
                    'record' => 'Тренировка уже закончилась.',
                ]);
            }

            $participants = $workout->occupyingRecords()->count();

            if ($participants >= $workout->room->capacity) {
                throw ValidationException::withMessages([
                    'record' => 'Все места на тренировке уже заняты подтверждёнными записями.',
                ]);
            }

            $record->update(['status_id' => Status::idOf(Status::Confirmed)]);

            $workout->current_participants = $participants + 1;
            $workout->save();
        });

        return back();
    }

    /**
     * Менеджер отклоняет запись: при переполнении или по другой причине. Место освобождается.
     */
    public function reject(Record $record): RedirectResponse
    {
        Gate::authorize('reject', $record);

        DB::transaction(function () use ($record) {
            $workout = Workout::lockForUpdate()->findOrFail($record->workout_id);
            $record = Record::with('status')->lockForUpdate()->findOrFail($record->id);
            Gate::authorize('reject', $record);

            if ($workout->workout_end->lessThanOrEqualTo(now())) {
                throw ValidationException::withMessages([
                    'record' => 'Тренировка уже закончилась.',
                ]);
            }

            $record->update(['status_id' => Status::idOf(Status::Rejected)]);

            // Отклонённая запись не может оставаться оплаченной — имитируем возврат
            if ($record->isPaid()) {
                $record->update(['payment_status' => PaymentStatus::Cancelled, 'paid_at' => null]);
            }

            $workout->current_participants = $workout->occupyingRecords()->count();
            $workout->save();
        });

        return back();
    }

    public function markAttendance(Request $request, Record $record): RedirectResponse
    {
        Gate::authorize('markAttendance', $record);
        $data = $request->validate(['attendance' => ['present', 'nullable', 'in:present,absent']]);

        DB::transaction(function () use ($record, $data) {
            $workout = Workout::whereKey($record->workout_id)->lockForUpdate()->firstOrFail();
            $currentRecord = Record::with('status')->whereKey($record->id)->lockForUpdate()->firstOrFail();
            $currentRecord->setRelation('workout', $workout);
            Gate::authorize('markAttendance', $currentRecord);

            $currentRecord->attendance = $data['attendance'];
            $currentRecord->save();
        });

        return back()->with('success', 'Посещаемость сохранена.');
    }

    public function destroy(Request $request, Record $record): RedirectResponse
    {
        Gate::authorize('delete', $record);

        $refunded = DB::transaction(function () use ($request, $record) {
            $workout = Workout::lockForUpdate()->findOrFail($record->workout_id);
            $currentRecord = Record::with('status')->lockForUpdate()->findOrFail($record->id);
            Gate::authorize('delete', $currentRecord);

            $refunded = $currentRecord->isPaid();

            if ($refunded) {
                $this->payments->refundDeletedBooking($currentRecord);
            }

            DB::table('booking_cancellations')->insert([
                'record_id' => $currentRecord->id,
                'workout_id' => $currentRecord->workout_id,
                'user_id' => $currentRecord->user_id,
                'cancelled_by_visitor' => $request->user()->id === $currentRecord->user_id && $currentRecord->reservesSeat(),
            ]);

            $currentRecord->delete();

            $workout->current_participants = $workout->occupyingRecords()->count();
            $workout->save();

            return $refunded;
        });

        return redirect()->route('records.index')
            ->with('success', $refunded ? 'Запись и оплата отменены.' : 'Запись отменена.');
    }
}
