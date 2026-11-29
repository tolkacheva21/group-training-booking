<?php

use App\Enums\WorkoutApprovalStatus;
use App\Models\Record;
use App\Models\Role;
use App\Models\Room;
use App\Models\Status;
use App\Models\User;
use App\Models\Workout;

function approvalUser(string $role = 'user'): User
{
    return User::factory()->create([
        'role_id' => Role::firstOrCreate(['name' => $role])->id,
    ]);
}

function approvalWorkout(?User $trainer = null): Workout
{
    $trainer ??= approvalUser('trainer');
    $room = Room::create(['number' => fake()->unique()->numberBetween(1, 999), 'capacity' => 10]);

    return Workout::create([
        'trainer_id' => $trainer->id,
        'room_id' => $room->id,
        'workout_start' => now()->addDay(),
        'workout_end' => now()->addDay()->addHour(),
    ]);
}

test('manager creates a pending workout that trainer must approve', function () {
    $trainer = approvalUser('trainer');
    $room = Room::create(['number' => 1, 'capacity' => 10]);

    $this->actingAs(approvalUser('manager'))->post(route('workouts.store'), [
        'trainer_id' => $trainer->id,
        'room_id' => $room->id,
        'workout_start' => now()->addDay()->format('Y-m-d H:i'),
        'workout_end' => now()->addDay()->addHour()->format('Y-m-d H:i'),
    ])->assertRedirect(route('workouts.index'));

    expect(Workout::sole()->approval_status)->toBe(WorkoutApprovalStatus::Pending);
});

test('trainer cannot create own workout', function () {
    $trainer = approvalUser('trainer');
    $room = Room::create(['number' => 1, 'capacity' => 10]);

    $this->actingAs($trainer)->post(route('workouts.store'), [
        'room_id' => $room->id,
        'workout_start' => now()->addDay()->format('Y-m-d H:i'),
        'workout_end' => now()->addDay()->addHour()->format('Y-m-d H:i'),
    ])->assertForbidden();

    expect(Workout::count())->toBe(0);
});

test('trainer approves pending workout assigned by manager', function () {
    $trainer = approvalUser('trainer');
    $workout = approvalWorkout($trainer);
    $workout->update(['approval_status' => WorkoutApprovalStatus::Pending, 'approved_at' => null]);

    $this->actingAs($trainer)->patch(route('workouts.approve', $workout))
        ->assertRedirect();

    expect($workout->fresh()->approval_status)->toBe(WorkoutApprovalStatus::Approved)
        ->and($workout->fresh()->approved_at)->not->toBeNull();
});

test('trainer rejects pending workout assigned by manager', function () {
    $trainer = approvalUser('trainer');
    $workout = approvalWorkout($trainer);
    $workout->update(['approval_status' => WorkoutApprovalStatus::Pending, 'approved_at' => null]);

    $this->actingAs($trainer)->patch(route('workouts.reject', $workout))
        ->assertRedirect();

    expect($workout->fresh()->approval_status)->toBe(WorkoutApprovalStatus::Rejected);
});

test('trainer cannot approve already approved workout', function () {
    $trainer = approvalUser('trainer');
    $workout = approvalWorkout($trainer);

    $this->actingAs($trainer)->patch(route('workouts.approve', $workout))
        ->assertForbidden();

    expect($workout->fresh()->approval_status)->toBe(WorkoutApprovalStatus::Approved);
});

test('trainer cannot approve workout that was rejected before', function () {
    $trainer = approvalUser('trainer');
    $workout = approvalWorkout($trainer);
    $workout->update(['approval_status' => WorkoutApprovalStatus::Rejected]);

    $this->actingAs($trainer)->patch(route('workouts.approve', $workout))
        ->assertForbidden();
});

test('trainer cannot reject workout with existing records', function () {
    $trainer = approvalUser('trainer');
    $workout = approvalWorkout($trainer);
    $workout->update(['approval_status' => WorkoutApprovalStatus::Pending, 'approved_at' => null]);

    Record::create([
        'workout_id' => $workout->id,
        'user_id' => approvalUser()->id,
        'status_id' => Status::idOf(Status::Pending),
    ]);

    $this->actingAs($trainer)->patch(route('workouts.reject', $workout))
        ->assertSessionHasErrors('workout');

    expect($workout->fresh()->approval_status)->toBe(WorkoutApprovalStatus::Pending);
});

test('user cannot book unapproved workout', function () {
    $trainer = approvalUser('trainer');
    $workout = approvalWorkout($trainer);
    $workout->update(['approval_status' => WorkoutApprovalStatus::Pending, 'approved_at' => null]);

    $user = approvalUser();

    $this->actingAs($user)->post(route('records.store'), ['workout_id' => $workout->id])
        ->assertSessionHasErrors('workout_id');

    expect(Record::count())->toBe(0);
});

test('user cannot book rejected workout', function () {
    $trainer = approvalUser('trainer');
    $workout = approvalWorkout($trainer);
    $workout->update(['approval_status' => WorkoutApprovalStatus::Rejected]);

    $user = approvalUser();

    $this->actingAs($user)->post(route('records.store'), ['workout_id' => $workout->id])
        ->assertSessionHasErrors('workout_id');

    expect(Record::count())->toBe(0);
});

test('user can book approved workout', function () {
    $trainer = approvalUser('trainer');
    $workout = approvalWorkout($trainer);

    $user = approvalUser();

    $this->actingAs($user)->post(route('records.store'), ['workout_id' => $workout->id])
        ->assertRedirect();

    expect(Record::count())->toBe(1);
});

test('available workouts shown only to users and only if approved', function () {
    $approved = approvalWorkout();
    $pending = approvalWorkout();
    $pending->update(['approval_status' => WorkoutApprovalStatus::Pending, 'approved_at' => null]);
    $rejected = approvalWorkout();
    $rejected->update(['approval_status' => WorkoutApprovalStatus::Rejected]);

    $user = approvalUser();

    $this->actingAs($user)->get(route('records.index'))
        ->assertOk()
        ->assertSee(route('records.store'), false)
        ->assertSee('name="workout_id" value="'.$approved->id.'"', false)
        ->assertDontSee('name="workout_id" value="'.$pending->id.'"', false)
        ->assertDontSee('name="workout_id" value="'.$rejected->id.'"', false);
});

test('manager reassigns workout to another trainer — new trainer must approve', function () {
    $trainer = approvalUser('trainer');
    $newTrainer = approvalUser('trainer');
    $room = Room::create(['number' => 1, 'capacity' => 10]);

    // Менеджер создаёт тренировку, тренер подтверждает
    $this->actingAs(approvalUser('manager'))->post(route('workouts.store'), [
        'trainer_id' => $trainer->id,
        'room_id' => $room->id,
        'workout_start' => now()->addDay()->setTime(10, 0)->format('Y-m-d H:i'),
        'workout_end' => now()->addDay()->setTime(11, 0)->format('Y-m-d H:i'),
    ])->assertSessionHasNoErrors();

    $workout = Workout::sole();
    $this->actingAs($trainer)->patch(route('workouts.approve', $workout))->assertRedirect();
    expect($workout->fresh()->approval_status)->toBe(WorkoutApprovalStatus::Approved);

    // Менеджер меняет тренера — согласование сбрасывается даже без записей
    $this->actingAs(approvalUser('manager'))
        ->put(route('workouts.update', $workout), [
            'trainer_id' => $newTrainer->id,
            'room_id' => $room->id,
            'workout_start' => now()->addDay()->setTime(10, 0)->format('Y-m-d H:i'),
            'workout_end' => now()->addDay()->setTime(11, 0)->format('Y-m-d H:i'),
        ])->assertSessionHasNoErrors();

    expect($workout->fresh()->approval_status)->toBe(WorkoutApprovalStatus::Pending)
        ->and($workout->fresh()->trainer_id)->toBe($newTrainer->id);
});

test('manager edits time — workout needs reapproval', function () {
    $trainer = approvalUser('trainer');
    $room = Room::create(['number' => 1, 'capacity' => 10]);
    $workout = approvalWorkout($trainer);

    $this->actingAs(approvalUser('manager'))
        ->put(route('workouts.update', $workout), [
            'trainer_id' => $trainer->id,
            'room_id' => $room->id,
            'workout_start' => now()->addDays(2)->format('Y-m-d H:i'),
            'workout_end' => now()->addDays(2)->addHour()->format('Y-m-d H:i'),
        ])->assertRedirect();

    expect($workout->fresh()->approval_status)->toBe(WorkoutApprovalStatus::Pending)
        ->and($workout->fresh()->approved_at)->toBeNull();
});

test('manager edits time — rejected workout needs reapproval', function () {
    $trainer = approvalUser('trainer');
    $room = Room::create(['number' => 1, 'capacity' => 10]);
    $workout = approvalWorkout($trainer);
    $workout->update(['approval_status' => WorkoutApprovalStatus::Rejected]);

    $this->actingAs(approvalUser('manager'))
        ->put(route('workouts.update', $workout), [
            'trainer_id' => $trainer->id,
            'room_id' => $room->id,
            'workout_start' => now()->addDays(2)->format('Y-m-d H:i'),
            'workout_end' => now()->addDays(2)->addHour()->format('Y-m-d H:i'),
        ])->assertRedirect();

    expect($workout->fresh()->approval_status)->toBe(WorkoutApprovalStatus::Pending);
});

test('manager edits only price — no reapproval needed', function () {
    $trainer = approvalUser('trainer');
    $room = Room::create(['number' => 1, 'capacity' => 10]);

    $start = now()->addDay()->setTime(10, 0)->format('Y-m-d H:i');
    $end = now()->addDay()->setTime(11, 0)->format('Y-m-d H:i');

    // Тренировка создаётся менеджером, тренер её подтверждает
    $this->actingAs(approvalUser('manager'))->post(route('workouts.store'), [
        'trainer_id' => $trainer->id,
        'room_id' => $room->id,
        'workout_start' => $start,
        'workout_end' => $end,
    ])->assertSessionHasNoErrors();

    $workout = Workout::sole();
    $this->actingAs($trainer)->patch(route('workouts.approve', $workout))->assertRedirect();
    expect($workout->fresh()->approval_status)->toBe(WorkoutApprovalStatus::Approved);

    $this->actingAs(approvalUser('manager'))
        ->put(route('workouts.update', $workout), [
            'trainer_id' => $trainer->id,
            'room_id' => $room->id,
            'workout_start' => $start,
            'workout_end' => $end,
            'price' => 2000,
        ])->assertRedirect();

    expect($workout->fresh()->approval_status)->toBe(WorkoutApprovalStatus::Approved);
});

test('trainer cannot edit workout of another trainer', function () {
    $trainer1 = approvalUser('trainer');
    $trainer2 = approvalUser('trainer');
    $room = Room::create(['number' => 1, 'capacity' => 10]);
    $workout = approvalWorkout($trainer1);

    $this->actingAs($trainer2)
        ->get(route('workouts.edit', $workout))
        ->assertForbidden();
});

test('only trainer can approve own pending workout', function (string $role) {
    $trainer = approvalUser('trainer');
    $workout = approvalWorkout($trainer);
    $workout->update(['approval_status' => WorkoutApprovalStatus::Pending, 'approved_at' => null]);

    $this->actingAs(approvalUser($role))
        ->patch(route('workouts.approve', $workout))
        ->assertForbidden();

    expect($workout->fresh()->approval_status)->toBe(WorkoutApprovalStatus::Pending);
})->with(['user', 'admin', 'manager']);

test('rejected workout does not occupy trainer or room', function () {
    $trainer = approvalUser('trainer');
    $room = Room::create(['number' => 1, 'capacity' => 10]);
    $otherRoom = Room::create(['number' => 2, 'capacity' => 10]);

    $first = Workout::create([
        'trainer_id' => $trainer->id,
        'room_id' => $room->id,
        'workout_start' => now()->addDay()->setTime(10, 0),
        'workout_end' => now()->addDay()->setTime(11, 0),
        'approval_status' => WorkoutApprovalStatus::Rejected,
    ]);

    $this->actingAs(approvalUser('manager'))
        ->post(route('workouts.store'), [
            'trainer_id' => $trainer->id,
            'room_id' => $room->id,
            'workout_start' => now()->addDay()->setTime(10, 30)->format('Y-m-d H:i'),
            'workout_end' => now()->addDay()->setTime(11, 30)->format('Y-m-d H:i'),
        ])->assertSessionHasNoErrors();

    expect(Workout::count())->toBe(2);
});

test('pending workout blocks resources for schedule check', function () {
    $trainer = approvalUser('trainer');
    $room = Room::create(['number' => 1, 'capacity' => 10]);

    $first = Workout::create([
        'trainer_id' => $trainer->id,
        'room_id' => $room->id,
        'workout_start' => now()->addDay()->setTime(10, 0),
        'workout_end' => now()->addDay()->setTime(11, 0),
        'approval_status' => WorkoutApprovalStatus::Pending,
    ]);

    $this->actingAs(approvalUser('manager'))
        ->post(route('workouts.store'), [
            'trainer_id' => $trainer->id,
            'room_id' => $room->id,
            'workout_start' => now()->addDay()->setTime(10, 30)->format('Y-m-d H:i'),
            'workout_end' => now()->addDay()->setTime(11, 30)->format('Y-m-d H:i'),
        ])->assertSessionHasErrors('trainer_id');

    expect(Workout::count())->toBe(1);
});
