<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\Record;
use App\Models\Room;
use App\Models\Status;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Запись посетителя на тренировку.
 *
 * Правила: записываться может только пользователь с ролью "user",
 * только на доступную тренировку и при наличии свободных мест.
 */
class BookingService
{
    public function __construct(private readonly PaymentSimulator $payments) {}

    /**
     * @throws ValidationException
     */
    public function book(User $user, int $workoutId): Record
    {
        if (! $user->can('book', Record::class)) {
            throw ValidationException::withMessages([
                'workout_id' => 'Записываться на тренировки могут только посетители.',
            ]);
        }

        $record = DB::transaction(function () use ($user, $workoutId) {
            $workout = Workout::lockForUpdate()->findOrFail($workoutId);
            $workout->setRelation('room', Room::whereKey($workout->room_id)->lockForUpdate()->firstOrFail());

            $this->ensureBookable($workout);

            if ($workout->trainer_id === $user->id) {
                throw ValidationException::withMessages([
                    'workout_id' => 'Нельзя записаться на собственную тренировку.',
                ]);
            }

            $alreadyExists = $workout->bookedRecords()->where('user_id', $user->id)->exists();

            if ($alreadyExists) {
                throw ValidationException::withMessages([
                    'workout_id' => 'Вы уже записаны на выбранную тренировку.',
                ]);
            }

            if ($workout->availableSeats() < 1) {
                throw ValidationException::withMessages([
                    'workout_id' => 'На тренировке нет свободных мест.',
                ]);
            }

            // Ожидающая запись сразу резервирует место.
            return Record::create([
                'workout_id' => $workout->id,
                'user_id' => $user->id,
                'status_id' => Status::idOf(Status::Pending),
                'payment_status' => PaymentStatus::Unpaid,
                'amount' => $workout->price,
            ]);
        }, 3);

        return $record;
    }

    /**
     * @throws ValidationException
     */
    public function ensureBookable(Workout $workout): void
    {
        if ($workout->isCancelled()) {
            throw ValidationException::withMessages([
                'workout_id' => 'Тренировка отменена, запись недоступна.',
            ]);
        }

        if ($workout->isRejected()) {
            throw ValidationException::withMessages([
                'workout_id' => 'Тренировку отклонил тренер, запись недоступна.',
            ]);
        }

        if (! $workout->isApproved()) {
            throw ValidationException::withMessages([
                'workout_id' => 'Тренировка ещё не подтверждена тренером, запись недоступна.',
            ]);
        }

        if ($workout->isFinished()) {
            throw ValidationException::withMessages([
                'workout_id' => 'Тренировка уже завершилась, запись недоступна.',
            ]);
        }

        if ($workout->hasStarted()) {
            throw ValidationException::withMessages([
                'workout_id' => 'Тренировка уже началась, запись недоступна.',
            ]);
        }
    }
}
