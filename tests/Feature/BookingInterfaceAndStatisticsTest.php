<?php

use App\Models\Record;
use App\Models\Room;
use App\Models\Status;

test('visitors can combine trainer date and price filters in the display timezone', function () {
    config(['app.display_timezone' => 'Europe/Saratov']);

    $match = createFutureWorkout();
    $match->update(['price' => 750, 'workout_start' => now()->addDay()->setTime(21, 0), 'workout_end' => now()->addDay()->setTime(22, 0)]);
    $date = $match->workout_start->copy()->setTimezone('Europe/Saratov')->toDateString();
    $wrongTrainer = createFutureWorkout();
    $wrongTrainer->update(['price' => 750, 'workout_start' => $match->workout_start, 'workout_end' => $match->workout_end]);
    $wrongPrice = createFutureWorkout($match->trainer);
    $wrongPrice->update(['price' => 1500, 'workout_start' => $match->workout_start, 'workout_end' => $match->workout_end]);
    $wrongDate = createFutureWorkout($match->trainer);
    $wrongDate->update(['price' => 750]);

    $this->actingAs(userWithRole('user'))->get(route('records.index', [
        'trainer_id' => $match->trainer_id,
        'date_from' => $date,
        'date_to' => $date,
        'price_min' => 700,
        'price_max' => 800,
    ]))->assertOk()->assertViewHas('workouts', fn ($workouts) => $workouts->modelKeys() === [$match->id]);
});

test('a pending unpaid booking holds a place until it is rejected or cancelled', function (bool $managerRejects) {
    $workout = createFutureWorkout();
    $workout->room->update(['capacity' => 1]);
    $visitor = userWithRole('user');
    $other = userWithRole('user');

    $this->actingAs($visitor)->post(route('records.store'), ['workout_id' => $workout->id])->assertSessionHasNoErrors();
    $record = Record::sole();

    $this->actingAs($other)->get(route('records.index'))
        ->assertOk()->assertSee('class="workout-row workout-row-full"', false)
        ->assertSee('Мест нет')->assertDontSee('Записаться');
    $this->post(route('records.store'), ['workout_id' => $workout->id])->assertSessionHasErrors('workout_id');

    if ($managerRejects) {
        $this->actingAs(userWithRole('manager'))->patch(route('records.reject', $record))->assertSessionHasNoErrors();
        $this->actingAs($visitor)->get(route('records.index'))->assertSee('Записаться');
    } else {
        $this->actingAs($visitor)->delete(route('records.destroy', $record))->assertSessionHasNoErrors();
    }

    $this->actingAs($other)->post(route('records.store'), ['workout_id' => $workout->id])->assertSessionHasNoErrors();
    expect($workout->availableSeats())->toBe(0);
})->with([true, false]);

test('room changes cannot displace existing pending bookings', function () {
    $workout = createFutureWorkout();
    $smallerRoom = Room::create(['number' => 1000, 'capacity' => 1]);
    $workout->room->update(['capacity' => 2]);

    foreach ([userWithRole('user'), userWithRole('user')] as $visitor) {
        $this->actingAs($visitor)->post(route('records.store'), ['workout_id' => $workout->id])->assertSessionHasNoErrors();
    }

    $this->actingAs(userWithRole('manager'))->put(route('rooms.update', $workout->room), ['capacity' => 1])
        ->assertSessionHasErrors('capacity');
    $this->put(route('workouts.update', $workout), [
        'trainer_id' => $workout->trainer_id,
        'room_id' => $smallerRoom->id,
        'workout_start' => $workout->workout_start->format('Y-m-d H:i'),
        'workout_end' => $workout->workout_end->format('Y-m-d H:i'),
    ])->assertSessionHasErrors('room_id');
});

test('attendance and monthly statistics reflect trainer marks and visitor cancellations', function () {
    $this->freezeTime();
    $workout = createFutureWorkout();
    $visitor = userWithRole('user');
    $attendee = userWithRole('user');
    $absentee = userWithRole('user');
    $payload = ['workout_id' => $workout->id];

    $this->actingAs($visitor)->post(route('records.store'), $payload)->assertSessionHasNoErrors();
    $this->delete(route('records.destroy', Record::sole()))->assertSessionHasNoErrors();
    $this->get(route('statistics.index'))->assertForbidden();

    $this->actingAs($attendee)->post(route('records.store'), $payload)->assertSessionHasNoErrors();
    $this->actingAs($absentee)->post(route('records.store'), $payload)->assertSessionHasNoErrors();
    $present = Record::where('user_id', $attendee->id)->sole();
    $absent = Record::where('user_id', $absentee->id)->sole();

    $this->actingAs($workout->trainer)->get(route('records.show', $present))
        ->assertOk()
        ->assertSee('value="present" disabled', false)
        ->assertSee('Отметить посещаемость можно с начала тренировки.');
    $this->patch(route('records.attendance', $present), ['attendance' => 'present'])->assertForbidden();
    $this->travelTo($workout->workout_start);
    $this->actingAs(userWithRole('trainer'))->patch(route('records.attendance', $present), ['attendance' => 'present'])->assertForbidden();
    $this->actingAs($workout->trainer);
    foreach ([route('workouts.show', $workout), route('records.index'), route('records.show', $present)] as $page) {
        $this->get($page)
            ->assertOk()
            ->assertSee('value="present" >Пришёл', false)
            ->assertSee('Не явился');
    }

    $this->patch(route('records.attendance', $present), ['attendance' => 'present'])->assertSessionHasNoErrors();
    $this->get(route('records.show', $present))->assertSee('Отмечено: пришёл');
    $this->patch(route('records.attendance', $absent), ['attendance' => 'absent'])->assertSessionHasNoErrors();
    expect($present->refresh()->hasStatus(Status::Pending))->toBeTrue();

    $previousWorkout = createFutureWorkout($workout->trainer);
    $previousStart = $workout->workout_start->startOfMonth()->subDay()->setTime(10, 0);
    $previousWorkout->update(['workout_start' => $previousStart, 'workout_end' => $previousStart->copy()->addHour()]);
    Record::create(['workout_id' => $previousWorkout->id, 'user_id' => $attendee->id, 'status_id' => Status::idOf(Status::Completed)]);

    $month = $workout->workout_start->format('Y-m');
    $this->get(route('statistics.index', ['month' => $month]))->assertForbidden();
    $this->actingAs(userWithRole('manager'))->get(route('statistics.index', ['month' => $month]))
        ->assertOk()
        ->assertViewHas('totals', fn ($totals) => (int) $totals->bookings === 3
            && (int) $totals->visitors === 3
            && (int) $totals->cancellations === 1
            && (int) $totals->attended === 1
            && (int) $totals->no_shows === 1)
        ->assertViewHas('trainers', fn ($trainers) => $trainers->first()->name === $workout->trainer->name)
        ->assertViewHas('averageMonthlyVisitors', 1 / 12);

    $this->actingAs(userWithRole('admin'))->get(route('statistics.index', ['month' => $month]))->assertOk();
});
