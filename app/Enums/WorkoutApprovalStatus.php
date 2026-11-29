<?php

namespace App\Enums;

/**
 * Статус согласования тренировки тренером.
 *
 * Менеджер и администратор создают тренировку со статусом "pending",
 * тренер подтверждает её или отклоняет.
 */
enum WorkoutApprovalStatus: string
{
    case Pending = 'pending';

    case Approved = 'approved';

    case Rejected = 'rejected';

    /**
     * Название статуса для отображения в интерфейсе.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Ожидает подтверждения',
            self::Approved => 'Подтверждена',
            self::Rejected => 'Отклонена тренером',
        };
    }
}
