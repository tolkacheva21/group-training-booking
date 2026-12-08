<?php

namespace App\Http\Controllers;

use App\Enums\WorkoutApprovalStatus;
use App\Models\Inventory;
use App\Models\Role;
use App\Models\Room;
use App\Models\User;
use App\Models\Workout;
use App\Services\WorkoutSchedule;
use App\Support\DisplayTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class WorkoutController extends Controller
{
    public function __construct(private readonly WorkoutSchedule $schedule) {}

    public function index(Request $request): View
    {
        // Тренер видит только тренировки, которые назначены ему.
        // Неподтверждённые показываются первыми, чтобы он не пропустил запрос.
        $workouts = Workout::with(['trainer', 'room'])
            ->when(
                Gate::denies('manage', Workout::class),
                fn ($query) => $query->where('trainer_id', $request->user()->id)
            )
            ->orderByRaw('case when approval_status = ? then 0 else 1 end', [WorkoutApprovalStatus::Pending->value])
            ->orderBy('workout_start')
            ->get();

        return view('workouts.index', compact('workouts'));
    }

    public function create(): View
    {
        Gate::authorize('create', Workout::class);

        return view('workouts.create', $this->formData());
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Workout::class);

        $this->forceTrainerForTrainerRole($request);

        $data = $request->validate($this->rules(), $this->messages());

        $data = $this->normalize($data, $request);
        $inventory = array_filter(Arr::pull($data, 'inventory', []), fn ($quantity) => $quantity !== null);

        DB::transaction(function () use ($data, $inventory) {
            $this->ensureInventoryAvailable($data, $inventory);
            $this->ensureScheduleAvailable($data);

            $workout = Workout::create($data + [
                'approval_status' => WorkoutApprovalStatus::Pending,
                'approved_at' => null,
            ]);

            $workout->inventories()->sync(array_map(fn ($quantity) => ['quantity' => (int) $quantity], $inventory));
        });

        return redirect()->route('workouts.index')
            ->with('success', Gate::allows('manage', Workout::class)
                ? 'Тренировка создана и отправлена тренеру на подтверждение.'
                : 'Тренировка создана.');
    }

    /**
     * Тренер подтверждает тренировку, назначенную менеджером. После этого
     * на неё можно записаться.
     */
    public function approve(Workout $workout): RedirectResponse
    {
        Gate::authorize('approve', $workout);

        DB::transaction(function () use ($workout) {
            $currentWorkout = Workout::whereKey($workout->id)->lockForUpdate()->firstOrFail();

            if (! $currentWorkout->needsApproval()) {
                throw ValidationException::withMessages([
                    'workout' => 'Эту тренировку уже нельзя подтвердить.',
                ]);
            }

            $this->schedule->ensureAvailable(
                $currentWorkout->workout_start,
                $currentWorkout->workout_end,
                $currentWorkout->trainer_id,
                $currentWorkout->room_id,
                $currentWorkout->id,
            );

            $currentWorkout->approve();
        });

        return back()->with('success', 'Тренировка подтверждена.');
    }

    /**
     * Тренер отклоняет тренировку, назначенную менеджером: она перестаёт
     * занимать тренера, зал и инвентарь, но остаётся в списке для истории.
     */
    public function reject(Workout $workout): RedirectResponse
    {
        Gate::authorize('reject', $workout);

        DB::transaction(function () use ($workout) {
            $currentWorkout = Workout::whereKey($workout->id)->lockForUpdate()->firstOrFail();

            if (! $currentWorkout->needsApproval()) {
                throw ValidationException::withMessages([
                    'workout' => 'Эту тренировку уже нельзя отклонить.',
                ]);
            }

            if ($currentWorkout->bookedRecords()->exists()) {
                throw ValidationException::withMessages([
                    'workout' => 'На тренировку уже есть записи, отклонить её нельзя.',
                ]);
            }

            $currentWorkout->reject();
        });

        return back()->with('success', 'Тренировка отклонена. Менеджер увидит отказ.');
    }

    public function show(Workout $workout): View
    {
        Gate::authorize('view', $workout);

        $workout->load(['trainer', 'room', 'inventories', 'records.user', 'records.status']);

        return view('workouts.show', compact('workout'));
    }

    public function edit(Workout $workout): View
    {
        Gate::authorize('update', $workout);

        return view('workouts.edit', ['workout' => $workout] + $this->formData($workout));
    }

    public function update(Request $request, Workout $workout): RedirectResponse
    {
        Gate::authorize('update', $workout);

        $this->forceTrainerForTrainerRole($request);

        $data = $request->validate($this->rules(), $this->messages());

        $data = $this->normalize($data, $request, $workout);
        $inventory = array_filter(Arr::pull($data, 'inventory', []), fn ($quantity) => $quantity !== null);

        DB::transaction(function () use ($workout, $data, $inventory) {
            $currentWorkout = Workout::whereKey($workout->id)->lockForUpdate()->firstOrFail();
            $room = Room::whereKey($data['room_id'])->lockForUpdate()->firstOrFail();

            $this->ensureInventoryAvailable($data, $inventory, $currentWorkout->id);
            $this->ensureScheduleAvailable($data, $currentWorkout->id);

            $participants = $currentWorkout->occupyingRecords()->count();

            if ($currentWorkout->bookedRecords()->count() > $room->capacity) {
                throw ValidationException::withMessages([
                    'room_id' => 'В выбранном зале недостаточно мест для уже записавшихся участников.',
                ]);
            }

            $needsReapproval = Gate::allows('manage', Workout::class)
                && ($this->needsReapproval($currentWorkout, $data) || $currentWorkout->isRejected());

            $currentWorkout->fill($data);
            $currentWorkout->current_participants = $participants;

            // Менеджер изменил ключевые условия тренировки или правит отклонённую —
            // тренер должен согласовать её заново. Если участники уже записаны, не сбрасываем.
            if ($needsReapproval && $participants === 0) {
                $currentWorkout->approval_status = WorkoutApprovalStatus::Pending;
                $currentWorkout->approved_at = null;
            }

            $currentWorkout->save();
            $currentWorkout->inventories()->sync(array_map(fn ($quantity) => ['quantity' => (int) $quantity], $inventory));
        });

        return redirect()->route('workouts.index')
            ->with('success', 'Тренировка изменена.');
    }

    public function destroy(Workout $workout): RedirectResponse
    {
        Gate::authorize('delete', $workout);

        $workout->delete();

        return redirect()->route('workouts.index')
            ->with('success', 'Тренировка удалена.');
    }

    /**
     * Данные для формы: тренер видит только себя, администратор и менеджер — всех тренеров.
     *
     * @return array<string, mixed>
     */
    private function formData(?Workout $workout = null): array
    {
        $user = request()->user();

        $trainers = Gate::allows('manage', Workout::class)
            ? User::trainers()->orderBy('name')->get()
            : User::trainers()->whereKey($user->id)->get();

        return [
            'trainers' => $trainers,
            'rooms' => Room::orderBy('number')->get(),
            'inventories' => Inventory::orderBy('name')->get(),
            'inventoryQuantities' => $workout?->inventories->pluck('pivot.quantity', 'id')->all() ?? [],
        ];
    }

    /**
     * Тренер не может назначить тренировку другому тренеру — только себе.
     * Значение подставляется до валидации, чтобы правило required не срабатывало.
     */
    private function forceTrainerForTrainerRole(Request $request): void
    {
        if (Gate::denies('manage', Workout::class)) {
            $request->merge(['trainer_id' => $request->user()->id]);
        }
    }

    /**
     * Преобразует локальное время формы в UTC и подставляет тренера/цену.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalize(array $data, Request $request, ?Workout $workout = null): array
    {
        // Тренер всегда создаёт тренировку для себя
        if (Gate::denies('manage', Workout::class)) {
            $data['trainer_id'] = $request->user()->id;
        }

        $data['workout_start'] = DisplayTime::toUtc($data['workout_start']);
        $data['workout_end'] = DisplayTime::toUtc($data['workout_end']);

        $data['price'] = $data['price'] ?? $workout?->price ?? 0;

        return $data;
    }

    /**
     * Проверяет, что тренер и зал свободны в указанный интервал.
     *
     * @param  array<string, mixed>  $data
     */
    private function ensureScheduleAvailable(array $data, ?int $exceptWorkoutId = null): void
    {
        $this->schedule->ensureAvailable(
            Carbon::parse($data['workout_start']),
            Carbon::parse($data['workout_end']),
            (int) $data['trainer_id'],
            (int) $data['room_id'],
            $exceptWorkoutId,
        );
    }

    /**
     * Проверяет, что выбранного инвентаря хватает на время тренировки
     * с учётом других тренировок, пересекающихся с ней по времени.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int|string, int|string>  $quantities
     */
    private function ensureInventoryAvailable(array $data, array $quantities, ?int $exceptWorkoutId = null): void
    {
        $items = Inventory::whereKey(array_keys($quantities))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $start = Carbon::parse($data['workout_start']);
        $end = Carbon::parse($data['workout_end']);

        foreach ($quantities as $id => $quantity) {
            $item = $items->get($id);

            if (! $item) {
                throw ValidationException::withMessages(['inventory' => 'Выбранный инвентарь не найден.']);
            }

            $available = $item->availableBetween($start, $end, $exceptWorkoutId);

            if ($quantity > $available) {
                throw ValidationException::withMessages([
                    "inventory.{$id}" => "Недостаточно инвентаря «{$item->name}»: "
                        ."на это время свободно {$available} из {$item->quantity}.",
                ]);
            }
        }
    }

    /**
     * Тренером может быть только пользователь с ролью trainer.
     *
     * @return array<string, array<int, mixed>>
     */
    private function rules(): array
    {
        return [
            'trainer_id' => ['required', 'integer',
                Rule::exists('users', 'id')->where(
                    fn ($query) => $query->whereIn('role_id', Role::where('name', 'trainer')->select('id'))
                ),
            ],
            'room_id' => ['required', 'integer', 'exists:rooms,id'],
            'workout_start' => ['required', 'date'],
            'workout_end' => ['required', 'date', 'after:workout_start'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'inventory' => ['sometimes', 'array'],
            'inventory.*' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'trainer_id.required' => 'Выберите тренера.',
            'trainer_id.exists' => 'Выбранный тренер не найден.',
            'room_id.required' => 'Выберите зал.',
            'room_id.exists' => 'Выбранный зал не найден.',
            'workout_start.required' => 'Укажите дату и время начала тренировки.',
            'workout_end.required' => 'Укажите дату и время окончания тренировки.',
            'workout_end.after' => 'Окончание должно быть позже начала.',
            'price.numeric' => 'Стоимость должна быть числом.',
            'price.min' => 'Стоимость не может быть отрицательной.',
            'inventory.*.integer' => 'Укажите целое количество инвентаря.',
            'inventory.*.min' => 'Количество инвентаря должно быть не меньше 1.',
        ];
    }

    /**
     * Проверяет, нужна ли переподтверждение при изменении ключевых параметров.
     *
     * @param  array<string, mixed>  $data
     */
    private function needsReapproval(Workout $workout, array $data): bool
    {
        return $workout->trainer_id !== (int) $data['trainer_id']
            || $workout->room_id !== (int) $data['room_id']
            || ! $workout->workout_start->equalTo(Carbon::parse($data['workout_start']))
            || ! $workout->workout_end->equalTo(Carbon::parse($data['workout_end']));
    }
}
