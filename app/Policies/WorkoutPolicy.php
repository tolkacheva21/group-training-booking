<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Workout;

class WorkoutPolicy
{
    /**
     * Admins and managers create, edit and delete workouts of all trainers.
     */
    public function manage(User $user): bool
    {
        return in_array($user->role?->name, ['admin', 'manager'], true);
    }

    /**
     * Trainers do not create workouts; they only respond to manager assignments.
     */
    public function create(User $user): bool
    {
        return $this->manage($user);
    }

    /**
     * Determine whether the user can view the workout and its records.
     */
    public function view(User $user, Workout $workout): bool
    {
        return $this->manage($user) || $workout->trainer_id === $user->id;
    }

    /**
     * Determine whether the user can edit the workout.
     */
    public function update(User $user, Workout $workout): bool
    {
        return $this->manage($user);
    }

    /**
     * Determine whether the user can delete the workout.
     */
    public function delete(User $user, Workout $workout): bool
    {
        return $this->manage($user);
    }

    /**
     * Trainer confirms the workout assigned to them by a manager.
     */
    public function approve(User $user, Workout $workout): bool
    {
        return $user->role?->name === 'trainer'
            && $workout->trainer_id === $user->id
            && $workout->needsApproval();
    }

    /**
     * Trainer declines the workout assigned to them by a manager.
     */
    public function reject(User $user, Workout $workout): bool
    {
        return $user->role?->name === 'trainer'
            && $workout->trainer_id === $user->id
            && $workout->needsApproval();
    }
}
