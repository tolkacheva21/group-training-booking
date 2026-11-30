<?php

namespace App\Models;

use App\Enums\WorkoutApprovalStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Workout extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'trainer_id',
        'room_id',
        'price',
        'workout_start',
        'workout_end',
        'cancelled_at',
        'approval_status',
        'approved_at',
    ];

    // Значения по умолчанию для новых моделей: совпадают с DEFAULT в БД.
    protected $attributes = [
        'approval_status' => 'approved',
    ];

    // обрабатывать как объекты дата и время
    protected $casts = [
        'workout_start' => 'datetime',
        'workout_end' => 'datetime',
        'cancelled_at' => 'datetime',
        'approved_at' => 'datetime',
        'price' => 'decimal:2',
        'approval_status' => WorkoutApprovalStatus::class,
    ];

    // тренировка принадлежит тренеру, тренер может иметь много тренировок
    public function trainer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'trainer_id');
    }

    // тренировка проводится в одном зале, зал может иметь много тренировок
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /** @return BelongsToMany<Inventory, $this> */
    public function inventories(): BelongsToMany
    {
        return $this->belongsToMany(Inventory::class)->withPivot('quantity');
    }

    // тренировка может иметь много записей
    public function records(): HasMany
    {
        return $this->hasMany(Record::class);
    }

    // места в зале занимают подтверждённые и завершённые записи
    public function occupyingRecords(): HasMany
    {
        return $this->records()->whereHas(
            'status',
            fn ($query) => $query->whereIn('name', [Status::Confirmed, Status::Completed])
        );
    }

    // все записи, которые резервируют место: ожидающие, подтверждённые и завершённые
    public function bookedRecords(): HasMany
    {
        return $this->records()->whereHas(
            'status',
            fn ($query) => $query->whereIn('name', [Status::Pending, Status::Confirmed, Status::Completed])
        );
    }

    /**
     * Тренировки, которые не были отменены и потому занимают ресурсы.
     */
    public function scopeNotCancelled(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    /**
     * Тренировки, которые тренер не отклонил.
     */
    public function scopeNotRejected(Builder $query): void
    {
        $query->where('approval_status', '!=', WorkoutApprovalStatus::Rejected);
    }

    /**
     * Тренировки, подтверждённые тренером: только их видят посетители.
     */
    public function scopeApproved(Builder $query): void
    {
        $query->where('approval_status', WorkoutApprovalStatus::Approved);
    }

    /**
     * Тренировки, которые занимают тренера, зал и инвентарь.
     */
    public function scopeOccupyingResources(Builder $query): void
    {
        $query->notCancelled()->notRejected();
    }

    /**
     * Тренировки, чей временной интервал пересекается с указанным.
     * Смежные интервалы (11:00 после 10:00–11:00) конфликтом не считаются.
     */
    public function scopeOverlapping(Builder $query, CarbonInterface $start, CarbonInterface $end, ?int $exceptWorkoutId = null): void
    {
        $query->where('workout_start', '<', $end)
            ->where('workout_end', '>', $start)
            ->when($exceptWorkoutId, fn (Builder $query) => $query->whereKeyNot($exceptWorkoutId));
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function isPendingApproval(): bool
    {
        return $this->approval_status === WorkoutApprovalStatus::Pending;
    }

    public function isRejected(): bool
    {
        return $this->approval_status === WorkoutApprovalStatus::Rejected;
    }

    public function isApproved(): bool
    {
        return $this->approval_status === WorkoutApprovalStatus::Approved;
    }

    /**
     * Тренер ещё не ответил на предложение менеджера.
     */
    public function needsApproval(): bool
    {
        return $this->isPendingApproval() && ! $this->isCancelled();
    }

    public function approve(): void
    {
        $this->update([
            'approval_status' => WorkoutApprovalStatus::Approved,
            'approved_at' => now(),
        ]);
    }

    public function reject(): void
    {
        $this->update([
            'approval_status' => WorkoutApprovalStatus::Rejected,
            'approved_at' => null,
        ]);
    }

    public function hasStarted(): bool
    {
        return $this->workout_start->lessThanOrEqualTo(now());
    }

    public function isFinished(): bool
    {
        return $this->workout_end->lessThanOrEqualTo(now());
    }

    /**
     * Можно ли записаться: тренировка не отменена, согласована тренером и ещё не началась.
     */
    public function isBookable(): bool
    {
        return ! $this->isCancelled()
            && $this->isApproved()
            && ! $this->hasStarted();
    }

    /**
     * Количество свободных мест с учётом всех активных записей.
     */
    public function availableSeats(): int
    {
        $capacity = (int) ($this->room?->capacity ?? 0);
        $booked = $this->booked_count ?? $this->bookedRecords()->count();

        return max(0, $capacity - (int) $booked);
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->isCancelled() => 'Отменена',
            $this->isRejected() => 'Отклонена тренером',
            $this->isPendingApproval() => 'Ожидает подтверждения тренером',
            $this->isFinished() => 'Завершена',
            $this->hasStarted() => 'Идёт',
            default => 'Запланирована',
        };
    }
}
